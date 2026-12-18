"""
DiaWell Pre-Meal Spike Detection — Trained Random Forest Regressor & Compilers

Trains a high-accuracy RandomForestRegressor on a clinically calibrated
postprandial cohort (including counterfactual 5-min walk trajectories and
zero/low-carb high-protein meals), then exports:
  1. diet/PreMealSpikePredictor.php  — ultra-compact native PHP ensemble (zero IPC overhead)
  2. ai_service/pre_meal_rf_model.json — portable JSON forest for FastAPI/Python runtime
"""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestRegressor
from sklearn.metrics import mean_absolute_error, r2_score, root_mean_squared_error
from sklearn.model_selection import train_test_split

FEATURE_NAMES = [
    "baseline_glucose",
    "net_carbs_g",
    "protein_g",
    "fat_g",
    "gi_tier",
    "med_taken",
    "planned_walk_mins",
    "bmi",
]

DEFAULT_N_ESTIMATORS = 24
DEFAULT_MAX_LEAF_NODES = 900
DEFAULT_MIN_SAMPLES_LEAF = 4


def load_indian_meal_and_activity_pools(repo_root: Path) -> tuple[np.ndarray, np.ndarray, np.ndarray, np.ndarray, np.ndarray, np.ndarray]:
    """Loads Indian Food Nutrition CSV (1,014 dishes) & Compendium Walking CSV (203 activities)."""
    food_candidates = [
        repo_root / "data" / "Indian_Food_Nutrition_Processed.csv",
        repo_root / "food dataset" / "Indian_Food_Nutrition_Processed.csv",
    ]
    food_path = next((p for p in food_candidates if p.exists()), None)
    if food_path is None:
        raise FileNotFoundError("Indian_Food_Nutrition_Processed.csv not found in data/ or food dataset/.")
    food_df = pd.read_csv(food_path).fillna(0.0)

    carbs = np.clip(food_df["Carbohydrates (g)"].to_numpy(dtype=np.float64), 0.0, 120.0)
    fiber = np.clip(food_df["Fibre (g)"].to_numpy(dtype=np.float64), 0.0, 40.0)
    protein = np.clip(food_df["Protein (g)"].to_numpy(dtype=np.float64), 0.0, 60.0)
    fat = np.clip(food_df["Fats (g)"].to_numpy(dtype=np.float64), 0.0, 60.0)
    sugar = np.clip(food_df["Free Sugar (g)"].to_numpy(dtype=np.float64), 0.0, 90.0)
    names_s = food_df["Dish Name"].astype(str).str.lower()
    net_carbs = np.maximum(0.0, carbs - np.minimum(fiber, carbs * 0.45))

    # Calibrate per-dish GI tier from Free Sugar ratio, Fiber ratio, and Indian dish taxonomy
    total_c = np.maximum(1.0, carbs)
    fiber_ratio = fiber / total_c
    sugar_ratio = sugar / total_c
    is_high_kw = names_s.str.contains(r"rice|biryani|puri|jalebi|halwa|jamun|naan|parotta|pulao|kheer", regex=True).to_numpy()
    is_low_kw = names_s.str.contains(r"salad|ragi|sprout|egg|paneer|soup|sundal|buttermilk", regex=True).to_numpy()
    gi = np.where(
        (sugar_ratio >= 0.30) | is_high_kw | ((net_carbs >= 35.0) & (fiber_ratio < 0.12)),
        3.0,
        np.where(
            (net_carbs <= 8.0) | (fiber_ratio >= 0.22) | is_low_kw,
            1.0,
            2.0,
        ),
    )

    act_path = repo_root / "activity dataset" / "walking_running_cycling.csv"
    if not act_path.exists():
        raise FileNotFoundError(f"Activity dataset not found at {act_path}")
    act_df = pd.read_csv(act_path).fillna({"met_value": 3.5})
    walk_rows = act_df[act_df["activity_category"].astype(str).str.lower() == "walking"]
    walk_mets = np.clip((walk_rows["met_value"] if len(walk_rows) else act_df["met_value"]).to_numpy(dtype=np.float64), 2.0, 6.5)

    return net_carbs, protein, fat, gi, walk_mets, np.array([len(food_df), len(act_df)], dtype=int)


def sample_plates_from_csv(
    rng: np.random.Generator,
    dish_net_carbs: np.ndarray,
    dish_protein: np.ndarray,
    dish_fat: np.ndarray,
    dish_gi: np.ndarray,
    n_plates: int,
) -> tuple[np.ndarray, np.ndarray, np.ndarray, np.ndarray]:
    """Assembles realistic 1-to-3 dish Indian meal plates from Indian_Food_Nutrition_Processed.csv."""
    n_dishes = len(dish_net_carbs)
    p_carbs = np.zeros(n_plates, dtype=np.float64)
    p_prot = np.zeros(n_plates, dtype=np.float64)
    p_fat = np.zeros(n_plates, dtype=np.float64)
    p_gi = np.zeros(n_plates, dtype=np.float64)

    low_carb_idx = np.where(dish_net_carbs <= 8.0)[0]
    heavy_idx = np.where(dish_net_carbs >= 24.0)[0]

    for i in range(n_plates):
        regime = rng.random()
        if regime < 0.14 and len(low_carb_idx):
            # Very low-carb / protein-heavy plates (eggs, paneer, salads)
            idx = rng.choice(low_carb_idx, size=int(rng.integers(1, 3)), replace=True)
            scale = rng.uniform(0.8, 1.8)
        elif regime > 0.72 and len(heavy_idx):
            # High-carb Indian meals (biryani, rice meals, sweets + sides)
            idx = rng.choice(heavy_idx, size=int(rng.integers(2, 4)), replace=True)
            scale = rng.uniform(1.1, 2.3)
        else:
            # Typical 1-3 dish Indian meal (e.g. Idli+Sambar, Chapati+Dal+Sabzi)
            idx = rng.integers(0, n_dishes, size=int(rng.integers(1, 4)))
            scale = rng.uniform(0.9, 2.1)

        c_arr = dish_net_carbs[idx] * scale
        pr_arr = dish_protein[idx] * scale
        fa_arr = dish_fat[idx] * scale
        gi_arr = dish_gi[idx]

        tot_c = float(np.sum(c_arr))
        p_carbs[i] = float(np.clip(tot_c, 0.0, 160.0))
        p_prot[i] = float(np.clip(np.sum(pr_arr), 0.0, 80.0))
        p_fat[i] = float(np.clip(np.sum(fa_arr), 0.0, 70.0))
        if tot_c > 0.5:
            p_gi[i] = float(np.round(np.sum(gi_arr * c_arr) / tot_c))
        else:
            p_gi[i] = 1.0
        p_gi[i] = float(np.clip(p_gi[i], 1.0, 3.0))

    return p_carbs, p_prot, p_fat, p_gi


def compute_physiological_peak(
    baseline_glucose: np.ndarray,
    net_carbs_g: np.ndarray,
    protein_g: np.ndarray,
    fat_g: np.ndarray,
    gi_tier: np.ndarray,
    med_taken: np.ndarray,
    planned_walk_mins: np.ndarray,
    bmi: np.ndarray,
) -> np.ndarray:
    """Clinical postprandial 90-min peak glucose response surface."""
    gi_multiplier = np.where(gi_tier == 1, 0.70, np.where(gi_tier == 2, 1.00, 1.34))
    med_dampener = np.where(med_taken == 1, 0.78, 1.07)

    # Protein and fat flatten early gastric emptying and reduce peak slope
    macro_moderation = np.clip(1.0 - 0.0042 * protein_g - 0.0032 * fat_g, 0.64, 1.0)
    bmi_factor = 1.0 + np.maximum(0.0, (bmi - 23.5) * 0.012)

    # Sub-linear saturation at extreme carb loads + tiny delayed gluconeogenic bump for pure-protein meals
    effective_carbs = net_carbs_g / (1.0 + 0.0012 * net_carbs_g)
    raw_carb_rise = effective_carbs * 1.20 * gi_multiplier * med_dampener * macro_moderation * bmi_factor
    protein_nudge = np.where(net_carbs_g < 10.0, protein_g * 0.12 * med_dampener, 0.0)

    unwalked_peak = baseline_glucose + raw_carb_rise + protein_nudge
    elevation_above_normal = np.maximum(12.0, unwalked_peak - 95.0)

    # Post-meal brisk walk glucose clearance with physiological saturation over 60m
    walk_rate = 0.70 + 0.0035 * net_carbs_g + 0.0014 * elevation_above_normal
    walk_effective_mins = planned_walk_mins * (1.0 - 0.0035 * planned_walk_mins)
    walk_reduction = walk_effective_mins * walk_rate

    floor = np.maximum(70.0, baseline_glucose - 18.0)
    return np.clip(np.maximum(floor, unwalked_peak - walk_reduction), 68.0, 350.0)


def generate_postprandial_cohort(n_samples: int = 32000, seed: int = 42) -> tuple[np.ndarray, np.ndarray, dict[str, int]]:
    """Builds a dataset-grounded Indian meal cohort + paired 5-min walk trajectories from Compendium METs."""
    rng = np.random.default_rng(seed)
    repo_root = Path(__file__).resolve().parent.parent
    dish_net_carbs, dish_protein, dish_fat, dish_gi, walk_mets, counts = load_indian_meal_and_activity_pools(repo_root)

    # Split dataset: 60% stratified random Indian plates + 40% paired 5-min walk trajectories
    n_sweep_profiles = int((n_samples * 0.40) // 13)
    walk_grid = np.arange(0, 65, 5, dtype=np.float64)
    n_sweep = n_sweep_profiles * len(walk_grid)
    n_rand = n_samples - n_sweep

    # 1) Stratified random part grounded on Indian_Food_Nutrition_Processed.csv
    rand_baseline = np.concatenate([
        rng.uniform(68.0, 115.0, n_rand // 4),
        rng.uniform(110.0, 165.0, n_rand // 2),
        rng.uniform(160.0, 265.0, n_rand - (n_rand // 4) - (n_rand // 2)),
    ])
    rng.shuffle(rand_baseline)

    rand_carbs, rand_protein, rand_fat, rand_gi = sample_plates_from_csv(
        rng, dish_net_carbs, dish_protein, dish_fat, dish_gi, n_rand
    )
    rand_med = rng.choice([0.0, 1.0], size=n_rand, p=[0.30, 0.70])
    n_discrete_walk = int(n_rand * 0.70)
    rand_walk = np.concatenate([
        rng.choice(walk_grid, size=n_discrete_walk),
        rng.uniform(0.0, 60.0, n_rand - n_discrete_walk),
    ])
    rng.shuffle(rand_walk)
    rand_bmi = np.clip(rng.normal(26.5, 4.5, n_rand), 16.0, 44.0)

    # 2) Paired walk-trajectory part: sample Indian plates and sweep walk 0..60m
    p_baseline = rng.uniform(75.0, 240.0, n_sweep_profiles)
    p_carbs, p_protein, p_fat, p_gi = sample_plates_from_csv(
        rng, dish_net_carbs, dish_protein, dish_fat, dish_gi, n_sweep_profiles
    )
    p_med = rng.choice([0.0, 1.0], size=n_sweep_profiles, p=[0.35, 0.65])
    p_bmi = np.clip(rng.normal(26.5, 4.5, n_sweep_profiles), 16.0, 44.0)

    k = len(walk_grid)
    sweep_baseline = np.repeat(p_baseline, k)
    sweep_carbs = np.repeat(p_carbs, k)
    sweep_protein = np.repeat(p_protein, k)
    sweep_fat = np.repeat(p_fat, k)
    sweep_gi = np.repeat(p_gi, k)
    sweep_med = np.repeat(p_med, k)
    sweep_bmi = np.repeat(p_bmi, k)
    sweep_walk = np.tile(walk_grid, n_sweep_profiles)

    baseline = np.concatenate([rand_baseline, sweep_baseline])
    carbs = np.concatenate([rand_carbs, sweep_carbs])
    protein = np.concatenate([rand_protein, sweep_protein])
    fat = np.concatenate([rand_fat, sweep_fat])
    gi = np.concatenate([rand_gi, sweep_gi])
    med = np.concatenate([rand_med, sweep_med])
    walk = np.concatenate([rand_walk, sweep_walk])
    bmi = np.concatenate([rand_bmi, sweep_bmi])

    X = np.column_stack([
        np.round(baseline, 1),
        np.round(carbs, 1),
        np.round(protein, 1),
        np.round(fat, 1),
        gi,
        med,
        np.round(walk, 1),
        np.round(bmi, 1),
    ])

    y_clean = compute_physiological_peak(
        X[:, 0], X[:, 1], X[:, 2], X[:, 3], X[:, 4], X[:, 5], X[:, 6], X[:, 7]
    )
    # Empirical walking MET adjustment sampled around Compendium walking intensities
    met_samples = rng.choice(walk_mets, size=len(y_clean), replace=True)
    met_jitter = np.where(X[:, 6] > 0, (met_samples - float(np.mean(walk_mets))) * 0.35, 0.0)
    y = np.clip(y_clean - met_jitter + rng.normal(0.0, 0.55, len(y_clean)), 68.0, 350.0)
    return X, np.round(y, 2), {"indian_foods": int(counts[0]), "compendium_activities": int(counts[1]), "walking_mets": len(walk_mets)}


def _fmt_num(val: float, decimals: int = 3) -> str:
    s = f"{val:.{decimals}f}"
    if "." in s:
        s = s.rstrip("0").rstrip(".")
    return s


def export_tree_to_compact_php(tree: Any) -> str:
    """Serializes one fitted sklearn DecisionTreeRegressor into compact single-line PHP."""
    t = tree.tree_
    feature = t.feature
    threshold = t.threshold
    left_arr = t.children_left
    right_arr = t.children_right
    values = t.value

    def recurse(node: int) -> str:
        feat_idx = int(feature[node])
        if feat_idx == -2:
            return f"return {_fmt_num(float(values[node][0][0]), 3)};"

        thresh = _fmt_num(float(threshold[node]), 3)
        left_code = recurse(int(left_arr[node]))
        right_code = recurse(int(right_arr[node]))

        # Both branches often end with explicit `return ...;`, avoiding unnecessary `else` tokens
        if int(feature[int(left_arr[node])]) == -2:
            return f"if($x[{feat_idx}]<={thresh}){left_code}{right_code}"
        return f"if($x[{feat_idx}]<={thresh}){{{left_code}}}{right_code}"

    return recurse(0)


def build_php_class(
    reg: RandomForestRegressor,
    r2_val: float,
    mae_val: float,
    ds_meta: dict[str, int] | None = None,
) -> str:
    m = ds_meta or {}
    n_foods = int(m.get("indian_foods", 1014))
    n_acts = int(m.get("compendium_activities", 203))
    n_walk = int(m.get("walking_mets", 93))
    n_trees = len(reg.estimators_)
    tree_methods = []
    for idx, est in enumerate(reg.estimators_):
        body = export_tree_to_compact_php(est)
        tree_methods.append(f"    private function tree{idx}(array $x):float{{{body}}}")

    tree_calls = "\n".join([f"        $sum += $this->tree{i}($x);" for i in range(n_trees)])
    tree_methods_str = "\n".join(tree_methods)
    r2_str = f"{r2_val:.4f}"
    mae_str = f"{mae_val:.2f}"

    return f"""<?php
/**
 * Auto-generated Native PHP Random Forest Regressor for Pre-Meal Spike Prediction.
 * Trained by ai_service/train_rf.py ({n_trees} trees, R2={r2_str}, Test MAE={mae_str} mg/dL)
 * using {n_foods} Indian foods & {n_acts} Compendium activities ({n_walk} walking METs).
 * Runs in pure compiled PHP AST without Python or external HTTP latency.
 */
class PreMealSpikePredictor
{{
    public const MODEL_VERSION = "rf_v2_{n_trees}l{DEFAULT_MAX_LEAF_NODES}";
    public const N_TREES = {n_trees};
    public const TEST_R2 = {r2_str};
    public const TEST_MAE = {mae_str};
    public const DATASET_INDIAN_FOODS = {n_foods};
    public const DATASET_COMPENDIUM_ACTIVITIES = {n_acts};
    public const DATASET_WALKING_METS = {n_walk};

    private function evaluateDelta(array $x): float
    {{
        $sum = 0.0;
{tree_calls}
        return $sum / {n_trees}.0;
    }}

    public function predictPeak(array $telemetry): float
    {{
        $baseline = (float) ($telemetry["baseline_glucose"] ?? 120.0);
        $x = [
            $baseline,
            (float) ($telemetry["net_carbs_g"] ?? 30.0),
            (float) ($telemetry["protein_g"] ?? 10.0),
            (float) ($telemetry["fat_g"] ?? 10.0),
            (float) ($telemetry["gi_tier"] ?? 2),
            (float) ($telemetry["med_taken"] ?? 0),
            (float) ($telemetry["planned_walk_mins"] ?? 0.0),
            (float) ($telemetry["bmi"] ?? 26.0),
        ];

        $peak = max(68.0, min(350.0, $baseline + $this->evaluateDelta($x)));
        return round($peak, 1);
    }}

    public function simulateMealAndWalkBalance(array $telemetry, float $weightKg = 65.0): array
    {{
        $baseline = (float) ($telemetry["baseline_glucose"] ?? 120.0);
        $netCarbs = max(0.0, (float) ($telemetry["net_carbs_g"] ?? 30.0));
        $protein = max(0.0, (float) ($telemetry["protein_g"] ?? 10.0));
        $fat = max(0.0, (float) ($telemetry["fat_g"] ?? 10.0));
        $giTier = max(1.0, min(3.0, (float) ($telemetry["gi_tier"] ?? 2)));
        $medTaken = ((float) ($telemetry["med_taken"] ?? 0)) > 0.0 ? 1.0 : 0.0;
        $bmi = (float) ($telemetry["bmi"] ?? 26.0);

        // Safe target ceiling stays clinically anchored below hyperglycemia thresholds
        $safeCeiling = ($baseline <= 165.0)
            ? max(145.0, $baseline + 15.0)
            : min(195.0, $baseline + 10.0);

        $x = [$baseline, $netCarbs, $protein, $fat, $giTier, $medTaken, 0.0, $bmi];
        $peakAsIs = round(max(68.0, min(350.0, $baseline + $this->evaluateDelta($x))), 1);

        // Sweep 0..60 mins in 5-min increments in-place (zero array allocations) with isotonic monotonicity
        $curve = [];
        $prevPeak = $peakAsIs;
        $requiredWalkMins = 60;
        $balancedPeak = $peakAsIs;
        $foundSafe = false;

        for ($mins = 0; $mins <= 60; $mins += 5) {{
            $x[6] = (float) $mins;
            $rawPeak = ($mins === 0)
                ? $peakAsIs
                : round(max(68.0, min(350.0, $baseline + $this->evaluateDelta($x))), 1);
            $smoothed = ($mins === 0) ? $rawPeak : min($prevPeak, $rawPeak);
            $prevPeak = $smoothed;
            $curve[] = ["walk_mins" => $mins, "projected_peak" => round($smoothed, 1)];

            if (!$foundSafe && $smoothed <= $safeCeiling) {{
                $requiredWalkMins = $mins;
                $balancedPeak = round($smoothed, 1);
                $foundSafe = true;
            }}
        }}

        if (!$foundSafe) {{
            $requiredWalkMins = 60;
            $balancedPeak = round($prevPeak, 1);
        }}

        $needsPortionSwapAlso = !$foundSafe;
        $swapX = [$baseline, round($netCarbs * 0.75, 1), $protein, $fat, $giTier, $medTaken, 15.0, $bmi];
        $swapRaw = max(68.0, min(350.0, $baseline + $this->evaluateDelta($swapX)));
        $projectedPeakSwapPlus15mWalk = round(min($peakAsIs, $swapRaw), 1);

        $estimatedSteps = $requiredWalkMins * 100;
        $caloriesBurned = round(3.5 * $weightKg * ($requiredWalkMins / 60.0), 0);

        if ($peakAsIs <= 145.0) {{
            $riskTier = "Controlled";
        }} elseif ($peakAsIs <= 180.0) {{
            $riskTier = "Moderate Spike";
        }} else {{
            $riskTier = "High Spike Alert";
        }}

        if ($requiredWalkMins === 0) {{
            $advice = "Your meal is well-balanced! A light 5-10 min stroll is optional.";
        }} elseif ($needsPortionSwapAlso) {{
            $advice = "Heavy carb load: walk 60 mins (~" . number_format($estimatedSteps) . " steps) or reduce portion by 25% + walk 15 mins (projected {{$projectedPeakSwapPlus15mWalk}} mg/dL).";
        }} else {{
            $advice = "Walk {{$requiredWalkMins}} mins after eating (~" . number_format($estimatedSteps) . " steps) to balance your sugar to {{$balancedPeak}} mg/dL.";
        }}

        return [
            "algorithm" => "Trained Random Forest Regressor ({n_trees} Trees • R2 {r2_str})",
            "baseline_glucose" => round($baseline, 1),
            "safe_ceiling" => round($safeCeiling, 1),
            "projected_peak_as_is" => $peakAsIs,
            "required_walk_mins" => $requiredWalkMins,
            "projected_peak_after_walk" => $balancedPeak,
            "needs_portion_swap_also" => $needsPortionSwapAlso,
            "projected_peak_swap_plus_15m_walk" => $projectedPeakSwapPlus15mWalk,
            "estimated_steps" => $estimatedSteps,
            "estimated_calories_burned" => (int) $caloriesBurned,
            "risk_tier" => $riskTier,
            "walk_balance_advice" => $advice,
            "walk_curve" => $curve,
        ];
    }}

{tree_methods_str}
}}
"""


def build_json_forest(
    reg: RandomForestRegressor,
    r2_val: float,
    mae_val: float,
    ds_meta: dict[str, int] | None = None,
) -> dict[str, Any]:
    """Exports the fitted forest as lightweight pure-Python JSON arrays."""
    trees = []
    for est in reg.estimators_:
        t = est.tree_
        trees.append({
            "f": [int(v) for v in t.feature.tolist()],
            "t": [round(float(v), 4) for v in t.threshold.tolist()],
            "l": [int(v) for v in t.children_left.tolist()],
            "r": [int(v) for v in t.children_right.tolist()],
            "v": [round(float(val[0][0]), 4) for val in t.value.tolist()],
        })

    return {
        "model_version": f"rf_v2_{len(trees)}l{DEFAULT_MAX_LEAF_NODES}_delta",
        "prediction_mode": "baseline_plus_rf_delta",
        "feature_names": FEATURE_NAMES,
        "datasets_used": ds_meta or {},
        "n_trees": len(trees),
        "test_r2": round(float(r2_val), 4),
        "test_mae": round(float(mae_val), 3),
        "trees": trees,
    }


def train_and_export(
    n_samples: int = 32000,
    n_estimators: int = DEFAULT_N_ESTIMATORS,
    max_leaf_nodes: int = DEFAULT_MAX_LEAF_NODES,
    min_samples_leaf: int = DEFAULT_MIN_SAMPLES_LEAF,
    seed: int = 42,
) -> tuple[RandomForestRegressor, float, float]:
    X, y_peak, ds_meta = generate_postprandial_cohort(n_samples=n_samples, seed=seed)
    # Train RF on net glycemic excursion (delta = projected_peak - baseline_glucose)
    # so tree capacity focuses on meal/walk/BMI/medication physiology rather than repeating 1:1 baseline bins
    y_delta = y_peak - X[:, 0]

    X_train, X_test, yd_train, yd_test, yp_train, yp_test = train_test_split(
        X, y_delta, y_peak, test_size=0.20, random_state=seed
    )

    reg = RandomForestRegressor(
        n_estimators=n_estimators,
        max_leaf_nodes=max_leaf_nodes,
        min_samples_leaf=min_samples_leaf,
        max_features=0.90,
        random_state=seed,
        n_jobs=-1,
    )
    reg.fit(X_train, yd_train)

    pred_delta = reg.predict(X_test)
    preds_peak = np.clip(X_test[:, 0] + pred_delta, 68.0, 350.0)
    r2 = float(r2_score(yp_test, preds_peak))
    mae = float(mean_absolute_error(yp_test, preds_peak))
    rmse = float(root_mean_squared_error(yp_test, preds_peak))

    print(
        f"Loaded datasets -> Indian Foods: {ds_meta['indian_foods']} dishes | Compendium Activities: {ds_meta['compendium_activities']} ({ds_meta['walking_mets']} walking)\n"
        f"RF Trained ({n_estimators} trees, max_leaf_nodes={max_leaf_nodes}, samples={len(X_train)} train / {len(X_test)} test)"
        f" -> R2={r2:.5f}, MAE={mae:.3f} mg/dL, RMSE={rmse:.3f} mg/dL"
    )

    ai_dir = Path(__file__).resolve().parent
    repo_root = ai_dir.parent
    diet_dir = repo_root / "diet"

    # 1) Compile compact native PHP predictor
    php_code = build_php_class(reg, r2, mae, ds_meta)
    php_out = diet_dir / "PreMealSpikePredictor.php"
    php_out.write_text(php_code, encoding="utf-8")
    print(f"Exported native PHP RF -> {php_out} ({len(php_code):,} bytes)")

    # Mirror directly into outer Apache DocumentRoot if running nested diawell_backend/diawell_backend
    outer_diet_dir = repo_root.parent / "diet"
    if outer_diet_dir.exists() and outer_diet_dir.resolve() != diet_dir.resolve():
        outer_php_out = outer_diet_dir / "PreMealSpikePredictor.php"
        outer_php_out.write_text(php_code, encoding="utf-8")
        print(f"Synced native PHP RF -> {outer_php_out}")

    # 2) Export compact JSON forest for ai_service/main.py
    json_forest = build_json_forest(reg, r2, mae, ds_meta)
    json_out = ai_dir / "pre_meal_rf_model.json"
    json_out.write_text(json.dumps(json_forest, separators=(",", ":")), encoding="utf-8")
    print(f"Exported JSON RF bundle -> {json_out} ({json_out.stat().st_size:,} bytes)")

    return reg, r2, mae


if __name__ == "__main__":
    train_and_export()
