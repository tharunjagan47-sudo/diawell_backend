"""
Offline Random Forest Regressor Trainer & Native PHP Compiler
for DiaWell's Pre-Meal Spike Simulator & Walk-to-Balance Engine.
Generates PreMealSpikePredictor.php with 100 regression trees and zero runtime API overhead.
"""

from pathlib import Path
import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestRegressor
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


def generate_postprandial_cohort(n_samples: int = 3000, seed: int = 42) -> pd.DataFrame:
    rng = np.random.default_rng(seed)

    baseline_glucose = np.clip(rng.normal(122.0, 26.0, n_samples), 70.0, 240.0)
    net_carbs_g = np.clip(rng.gamma(3.2, 16.0, n_samples), 5.0, 140.0)
    protein_g = np.clip(rng.gamma(2.5, 8.0, n_samples), 2.0, 65.0)
    fat_g = np.clip(rng.gamma(2.2, 7.0, n_samples), 1.0, 55.0)
    gi_tier = rng.choice([1, 2, 3], size=n_samples, p=[0.28, 0.42, 0.30])
    med_taken = rng.choice([0, 1], size=n_samples, p=[0.25, 0.75])
    planned_walk_mins = rng.uniform(0.0, 60.0, n_samples)
    bmi = np.clip(rng.normal(26.5, 4.2, n_samples), 16.0, 44.0)

    gi_multiplier = np.where(gi_tier == 1, 0.72, np.where(gi_tier == 2, 1.0, 1.32))
    med_dampener = np.where(med_taken == 1, 0.80, 1.08)
    macro_moderation = np.clip(1.0 - 0.004 * protein_g - 0.003 * fat_g, 0.68, 1.0)
    bmi_factor = 1.0 + np.maximum(0.0, (bmi - 24.0) * 0.012)

    raw_carb_rise = net_carbs_g * 1.18 * gi_multiplier * med_dampener * macro_moderation * bmi_factor
    walk_reduction = planned_walk_mins * (0.72 + 0.004 * net_carbs_g)
    projected_90min_glucose = np.clip(
        baseline_glucose + raw_carb_rise - walk_reduction + rng.normal(0, 4.5, n_samples),
        68.0,
        340.0,
    )

    return pd.DataFrame(
        {
            "baseline_glucose": np.round(baseline_glucose, 1),
            "net_carbs_g": np.round(net_carbs_g, 1),
            "protein_g": np.round(protein_g, 1),
            "fat_g": np.round(fat_g, 1),
            "gi_tier": gi_tier,
            "med_taken": med_taken,
            "planned_walk_mins": np.round(planned_walk_mins, 1),
            "bmi": np.round(bmi, 1),
            "projected_90min_glucose": np.round(projected_90min_glucose, 1),
        }
    )


def export_tree_to_php(tree, indent: str = "        ") -> str:
    t = tree.tree_

    def recurse(node: int, depth: int) -> str:
        pad = indent + ("    " * depth)
        if t.feature[node] != -2:
            feat_idx = int(t.feature[node])
            thresh = float(t.threshold[node])
            left = recurse(int(t.children_left[node]), depth + 1)
            right = recurse(int(t.children_right[node]), depth + 1)
            return f"{pad}if ($x[{feat_idx}] <= {thresh:.6f}) {{\n{left}\n{pad}}} else {{\n{right}\n{pad}}}"
        val = float(t.value[node][0][0])
        return f"{pad}return {val:.6f};"

    return recurse(0, 0)


def build_php_class(reg: RandomForestRegressor) -> str:
    n_trees = len(reg.estimators_)
    tree_methods = []
    for idx, est in enumerate(reg.estimators_):
        body = export_tree_to_php(est)
        tree_methods.append(f"    private function tree{idx}(array $x): float\n    {{\n{body}\n    }}")

    tree_calls = "\n".join([f"        $sum += $this->tree{i}($x);" for i in range(n_trees)])

    return f"""<?php
/**
 * Auto-generated Native PHP Random Forest Regressor ({n_trees} Trees)
 * for Pre-Meal Spike Simulation & Walk-to-Balance Optimization.
 */
class PreMealSpikePredictor
{{
    public function predictPeak(array $telemetry): float
    {{
        $x = [
            (float) ($telemetry["baseline_glucose"] ?? 120.0),
            (float) ($telemetry["net_carbs_g"] ?? 30.0),
            (float) ($telemetry["protein_g"] ?? 10.0),
            (float) ($telemetry["fat_g"] ?? 8.0),
            (float) ($telemetry["gi_tier"] ?? 2),
            (float) ($telemetry["med_taken"] ?? 1),
            (float) ($telemetry["planned_walk_mins"] ?? 0.0),
            (float) ($telemetry["bmi"] ?? 24.0),
        ];

        $sum = 0.0;
{tree_calls}
        return round($sum / {n_trees}.0, 1);
    }}

    public function simulateMealAndWalkBalance(array $telemetry, float $weightKg = 65.0): array
    {{
        $baseline = (float) ($telemetry["baseline_glucose"] ?? 120.0);
        $netCarbs = (float) ($telemetry["net_carbs_g"] ?? 30.0);
        $safeCeiling = max(145.0, $baseline + 15.0);

        $asIsTelemetry = $telemetry;
        $asIsTelemetry["planned_walk_mins"] = 0.0;
        $peakAsIs = $this->predictPeak($asIsTelemetry);

        // Sweep 0..60 mins in 5-min increments with monotonic smoothing
        $curve = [];
        $prevPeak = $peakAsIs;
        $requiredWalkMins = 60;
        $balancedPeak = $peakAsIs;
        $foundSafe = false;

        for ($mins = 0; $mins <= 60; $mins += 5) {{
            $t = $telemetry;
            $t["planned_walk_mins"] = (float) $mins;
            $rawPeak = $this->predictPeak($t);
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
        $swapTelemetry = $telemetry;
        $swapTelemetry["net_carbs_g"] = round($netCarbs * 0.75, 1);
        $swapTelemetry["planned_walk_mins"] = 15.0;
        $projectedPeakSwapPlus15mWalk = $this->predictPeak($swapTelemetry);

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
            "algorithm" => "Native Random Forest Regressor ({n_trees} Trees)",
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

{chr(10).join(tree_methods)}
}}
"""


def main() -> None:
    df = generate_postprandial_cohort(n_samples=3000, seed=42)
    X = df[FEATURE_NAMES]
    y = df["projected_90min_glucose"]

    X_train, X_test, y_train, y_test = train_test_split(X, y, test_size=0.2, random_state=42)
    reg = RandomForestRegressor(n_estimators=100, max_depth=7, random_state=42)
    reg.fit(X_train, y_train)
    r2 = reg.score(X_test, y_test)

    php_code = build_php_class(reg)
    out_path = Path(__file__).resolve().parent / "PreMealSpikePredictor.php"
    out_path.write_text(php_code, encoding="utf-8")
    print(f"Generated {out_path} | Regressor R2: {r2:.3f}")


if __name__ == "__main__":
    main()
