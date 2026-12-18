"""
Offline training & native PHP transpiler for DiaWell's Random Forest Ensemble.
Generates RandomForestPredictor.php with 100 classifier trees + 100 regressor trees
and zero external dependencies.
"""

from pathlib import Path
import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestClassifier, RandomForestRegressor
from sklearn.model_selection import train_test_split

FEATURE_NAMES = [
    "avg_glucose",
    "glucose_std",
    "time_in_target_pct",
    "high_spike_count",
    "med_adherence_pct",
    "avg_daily_carbs",
    "high_carb_meals_count",
    "total_active_mins",
    "bmi",
]

RISK_LABELS = {
    0: "Low Glycemic Risk • Optimal Control",
    1: "Moderate Glycemic Risk • Actionable Variance",
    2: "High Glycemic Risk • Clinical Review Recommended",
}


def load_clinical_datasets(repo_root: Path) -> dict[str, pd.DataFrame | int]:
    """Loads DiaWell's food, physical activity, and medication CSV datasets."""
    food_candidates = [
        repo_root / "data" / "Indian_Food_Nutrition_Processed.csv",
        repo_root / "food dataset" / "Indian_Food_Nutrition_Processed.csv",
    ]
    food_path = next((p for p in food_candidates if p.exists()), None)
    if food_path is None:
        raise FileNotFoundError("Indian_Food_Nutrition_Processed.csv not found in data/ or food dataset/.")
    food_df = pd.read_csv(food_path).fillna(0.0)

    act_path = repo_root / "activity dataset" / "walking_running_cycling.csv"
    if not act_path.exists():
        raise FileNotFoundError(f"Activity dataset not found at {act_path}")
    act_df = pd.read_csv(act_path).fillna({"met_value": 3.5})

    meds_path = repo_root / "meds_common.csv"
    diab_meds_count = 0
    if meds_path.exists():
        med_cols = pd.read_csv(meds_path, usecols=["primary_ingredient", "therapeutic_class"])
        mask = med_cols["therapeutic_class"].astype(str).str.contains("DIAB", case=False, na=False) | med_cols[
            "primary_ingredient"
        ].astype(str).str.contains("Metformin|Glimepiride|Insulin|Sitagliptin|Gliclazide", case=False, na=False)
        diab_meds_count = int(mask.sum())

    return {
        "food_df": food_df,
        "act_df": act_df,
        "diab_meds_count": diab_meds_count,
    }


def generate_dataset_grounded_cohort(
    food_df: pd.DataFrame,
    act_df: pd.DataFrame,
    diab_meds_count: int = 0,
    n_samples: int = 3500,
    seed: int = 42,
) -> pd.DataFrame:
    """Builds a patient-week training cohort sampled directly from DiaWell's CSV datasets."""
    rng = np.random.default_rng(seed)
    control = rng.beta(2.1, 2.0, size=n_samples)

    dish_carbs = np.clip(food_df["Carbohydrates (g)"].to_numpy(dtype=float), 0.0, 120.0)
    dish_fiber = np.clip(food_df["Fibre (g)"].to_numpy(dtype=float), 0.0, 40.0)
    dish_sugar = np.clip(food_df["Free Sugar (g)"].to_numpy(dtype=float), 0.0, 90.0)
    n_dishes = len(dish_carbs)

    # Low-GI / balanced dishes vs carb-heavy dishes in Indian_Food_Nutrition_Processed.csv
    low_carb_idx = np.where((dish_carbs <= 20.0) & (dish_sugar <= 8.0))[0]
    high_carb_idx = np.where(dish_carbs >= 22.0)[0]
    all_idx = np.arange(n_dishes)

    act_mets = np.clip(act_df["met_value"].to_numpy(dtype=float), 1.5, 16.0)

    avg_daily_carbs = np.zeros(n_samples, dtype=float)
    high_carb_meals_count = np.zeros(n_samples, dtype=int)
    avg_daily_fiber = np.zeros(n_samples, dtype=float)
    avg_daily_sugar = np.zeros(n_samples, dtype=float)
    total_active_mins = np.zeros(n_samples, dtype=float)
    avg_met = np.zeros(n_samples, dtype=float)

    for i in range(n_samples):
        c = control[i]
        # Sample 14 meal items across a 7-day patient window biased by glycemic discipline
        p_high = float(np.clip(0.85 - 0.65 * c, 0.12, 0.90))
        n_high = int(rng.binomial(14, p_high))
        chosen_high = rng.choice(high_carb_idx if len(high_carb_idx) else all_idx, size=n_high, replace=True)
        chosen_low = rng.choice(low_carb_idx if len(low_carb_idx) else all_idx, size=14 - n_high, replace=True)
        meal_idx = np.concatenate([chosen_high, chosen_low])
        portion_mult = rng.uniform(1.15 - 0.35 * c, 2.55 - 0.85 * c, size=14)

        meal_carbs = dish_carbs[meal_idx] * portion_mult
        meal_fiber = dish_fiber[meal_idx] * portion_mult
        meal_sugar = dish_sugar[meal_idx] * portion_mult

        avg_daily_carbs[i] = float(np.clip(np.sum(meal_carbs) / 7.0, 45.0, 390.0))
        high_carb_meals_count[i] = int(np.clip(np.sum(meal_carbs > 60.0), 0, 25))
        avg_daily_fiber[i] = float(np.sum(meal_fiber) / 7.0)
        avg_daily_sugar[i] = float(np.sum(meal_sugar) / 7.0)

        # Sample weekly Compendium workouts (0 to 7 sessions/week)
        n_sessions = int(rng.binomial(7, float(np.clip(0.15 + 0.72 * c, 0.05, 0.95))))
        if n_sessions > 0:
            sess_mets = rng.choice(act_mets, size=n_sessions, replace=True)
            sess_mins = rng.uniform(12.0 + 18.0 * c, 32.0 + 35.0 * c, size=n_sessions)
            total_active_mins[i] = float(np.clip(np.sum(sess_mins), 0.0, 420.0))
            avg_met[i] = float(np.mean(sess_mets))
        else:
            total_active_mins[i] = 0.0
            avg_met[i] = 3.0

    # Medication adherence anchored on diabetes regimen dataset presence
    regimen_complexity_drag = 2.0 if diab_meds_count > 1000 else 0.0
    med_adherence_pct = np.clip(
        control * 76.0 + (21.0 - regimen_complexity_drag) + rng.normal(0, 9.5, n_samples),
        0.0,
        100.0,
    )

    carb_load_effect = 0.19 * (avg_daily_carbs - 145.0) + 0.24 * (avg_daily_sugar - 15.0) - 0.35 * (avg_daily_fiber - 8.0)
    exercise_effect = 0.11 * (total_active_mins * (avg_met / 4.5) - 90.0)
    adherence_effect = 0.42 * (med_adherence_pct - 72.0)

    avg_glucose = np.clip(
        162.0 + carb_load_effect - exercise_effect - adherence_effect - 34.0 * (control - 0.5) + rng.normal(0, 12.0, n_samples),
        68.0,
        320.0,
    )
    glucose_std = np.clip(
        50.0 - control * 30.0 + 0.06 * np.maximum(0.0, avg_daily_carbs - 140.0) + rng.normal(0, 6.5, n_samples),
        6.0,
        95.0,
    )
    time_in_target_pct = np.clip(
        105.0 - 0.42 * np.maximum(0.0, avg_glucose - 95.0) - 0.35 * glucose_std + rng.normal(0, 6.0, n_samples),
        0.0,
        100.0,
    )
    high_spike_count = np.clip(
        np.round(high_carb_meals_count * 0.65 + np.maximum(0.0, avg_glucose - 135.0) * 0.08 + rng.normal(0, 1.5, n_samples)),
        0,
        35,
    ).astype(int)
    bmi = np.clip(31.2 - control * 7.6 + 0.015 * (avg_daily_carbs - 160.0) + rng.normal(0, 2.7, n_samples), 16.0, 46.0)

    risk_score = (
        (avg_glucose > 180).astype(int) * 2
        + ((avg_glucose > 140) & (avg_glucose <= 180)).astype(int)
        + (time_in_target_pct < 50).astype(int) * 2
        + ((time_in_target_pct >= 50) & (time_in_target_pct < 70)).astype(int)
        + (glucose_std > 40).astype(int)
        + (med_adherence_pct < 65).astype(int)
        + (high_spike_count >= 5).astype(int)
    )
    risk_class = np.where(risk_score >= 4, 2, np.where(risk_score >= 2, 1, 0))

    next_7d_avg_glucose = np.clip(
        avg_glucose
        - 0.14 * (med_adherence_pct - 70.0)
        - 0.05 * (total_active_mins - 90.0)
        + 0.08 * (avg_daily_carbs - 150.0)
        + 0.14 * (glucose_std - 25.0)
        + rng.normal(0, 5.0, n_samples),
        70.0,
        310.0,
    )

    return pd.DataFrame(
        {
            "avg_glucose": np.round(avg_glucose, 1),
            "glucose_std": np.round(glucose_std, 1),
            "time_in_target_pct": np.round(time_in_target_pct, 1),
            "high_spike_count": high_spike_count,
            "med_adherence_pct": np.round(med_adherence_pct, 1),
            "avg_daily_carbs": np.round(avg_daily_carbs, 1),
            "high_carb_meals_count": high_carb_meals_count,
            "total_active_mins": np.round(total_active_mins, 1),
            "bmi": np.round(bmi, 1),
            "risk_class": risk_class,
            "next_7d_avg_glucose": np.round(next_7d_avg_glucose, 1),
        }
    )


def export_tree_to_php(tree, is_classifier: bool, indent: str = "        ") -> str:
    t = tree.tree_

    def recurse(node: int, depth: int) -> str:
        pad = indent + ("    " * depth)
        if t.feature[node] != -2:
            feat_idx = int(t.feature[node])
            thresh = float(t.threshold[node])
            left = recurse(int(t.children_left[node]), depth + 1)
            right = recurse(int(t.children_right[node]), depth + 1)
            return f"{pad}if ($x[{feat_idx}] <= {thresh:.6f}) {{\n{left}\n{pad}}} else {{\n{right}\n{pad}}}"
        if is_classifier:
            counts = t.value[node][0]
            total = float(np.sum(counts)) or 1.0
            probs = [f"{c / total:.6f}" for c in counts]
            return f"{pad}return [{', '.join(probs)}];"
        val = float(t.value[node][0][0])
        return f"{pad}return {val:.6f};"

    return recurse(0, 0)


def build_php_class(
    clf: RandomForestClassifier,
    reg: RandomForestRegressor,
    meta: dict[str, int | float] | None = None,
) -> str:
    m = meta or {}
    n_samples = int(m.get("n_samples", 3500))
    n_foods = int(m.get("n_foods", 1014))
    n_acts = int(m.get("n_activities", 203))
    n_meds = int(m.get("diab_meds_count", 0))
    cls_acc = float(m.get("cls_acc", 0.974))
    reg_r2 = float(m.get("reg_r2", 0.983))
    clf_methods = []
    for idx, est in enumerate(clf.estimators_):
        body = export_tree_to_php(est, is_classifier=True)
        clf_methods.append(f"    private function clfTree{idx}(array $x): array\n    {{\n{body}\n    }}")

    reg_methods = []
    for idx, est in enumerate(reg.estimators_):
        body = export_tree_to_php(est, is_classifier=False)
        reg_methods.append(f"    private function regTree{idx}(array $x): float\n    {{\n{body}\n    }}")

    clf_calls = "\n".join(
        [
            f"        $p = $this->clfTree{i}($x); $votes[0] += $p[0]; $votes[1] += $p[1]; $votes[2] += $p[2];"
            for i in range(len(clf.estimators_))
        ]
    )
    reg_calls = "\n".join(
        [f"        $regSum += $this->regTree{i}($x);" for i in range(len(reg.estimators_))]
    )

    n_trees = len(clf.estimators_)
    return f"""<?php
/**
 * Auto-generated Native PHP Random Forest Ensemble ({n_trees} Classifier Trees + {n_trees} Regressor Trees).
 * Trained on {n_samples} dataset-grounded rows ({n_foods} Indian foods, {n_acts} Compendium activities, {n_meds} diabetes meds).
 * Classifier Acc: {cls_acc:.3f} | Regressor R2: {reg_r2:.3f} | Zero external dependencies.
 */
class RandomForestPredictor
{{
    public const MODEL_SAMPLES = {n_samples};
    public const DATASET_INDIAN_FOODS = {n_foods};
    public const DATASET_COMPENDIUM_ACTIVITIES = {n_acts};
    public const DATASET_DIABETES_MEDS = {n_meds};
    public const CLF_TEST_ACC = {cls_acc:.3f};
    public const REG_TEST_R2 = {reg_r2:.3f};

    private const RISK_LABELS = [
        0 => "Low Glycemic Risk • Optimal Control",
        1 => "Moderate Glycemic Risk • Actionable Variance",
        2 => "High Glycemic Risk • Clinical Review Recommended",
    ];

    public function predict(array $features): array
    {{
        $rawAvgGlucose = (float) ($features["avg_glucose"] ?? 120.0);
        $hasGlucoseLogs = $rawAvgGlucose > 0.0;
        $avgGlucose = $hasGlucoseLogs ? $rawAvgGlucose : 120.0;
        $glucoseStd = (float) ($features["glucose_std"] ?? 0.0);
        $timeInTarget = (float) ($features["time_in_target_pct"] ?? 0.0);
        $highSpikes = (float) ($features["high_spike_count"] ?? 0);
        $medAdherence = (float) ($features["med_adherence_pct"] ?? 100.0);
        $avgDailyCarbs = (float) ($features["avg_daily_carbs"] ?? 0.0);
        $highCarbMeals = (float) ($features["high_carb_meals_count"] ?? 0);
        $totalActiveMins = (float) ($features["total_active_mins"] ?? 0.0);
        $bmi = (float) ($features["bmi"] ?? 24.0);

        $x = [
            $avgGlucose,
            $glucoseStd,
            $timeInTarget,
            $highSpikes,
            $medAdherence,
            $avgDailyCarbs,
            $highCarbMeals,
            $totalActiveMins,
            $bmi,
        ];

        $votes = [0.0, 0.0, 0.0];
{clf_calls}

        $nClf = {n_trees}.0;
        $probs = [$votes[0] / $nClf, $votes[1] / $nClf, $votes[2] / $nClf];
        $bestClass = 0;
        if ($probs[1] > $probs[$bestClass]) $bestClass = 1;
        if ($probs[2] > $probs[$bestClass]) $bestClass = 2;

        $confidencePct = round(max($probs) * 100.0, 1);
        $riskLevel = self::RISK_LABELS[$bestClass] ?? self::RISK_LABELS[1];

        $regSum = 0.0;
{reg_calls}
        $pred7dGlucose = round($regSum / {n_trees}.0, 1);
        $pred7dEhba1c = round(($pred7dGlucose + 46.7) / 28.7, 1);

        $drivers = [];
        if ($medAdherence < 80.0) {{
            $drivers[] = "Low medication adherence (" . round($medAdherence) . "% < 80% target)";
        }}
        if ($highCarbMeals >= 2 || $avgDailyCarbs > 180.0) {{
            $drivers[] = "Elevated carbohydrate load (" . (int) $highCarbMeals . " high-carb meals >60g, avg " . round($avgDailyCarbs) . "g/day)";
        }}
        if ($glucoseStd > 30.0 || $highSpikes >= 3) {{
            $drivers[] = "High glycemic variability (SD " . round($glucoseStd, 1) . " mg/dL, " . (int) $highSpikes . " spikes >180 mg/dL)";
        }}
        if ($totalActiveMins < 60.0) {{
            $drivers[] = "Low physical activity (" . round($totalActiveMins) . " mins < 60 mins)";
        }}
        if (empty($drivers)) {{
            $drivers[] = "Stable glycemic variability, medication adherence, and lifestyle balance";
        }}

        $keyDrivers = array_slice($drivers, 0, 3);
        $driverSummary = implode("; ", $keyDrivers);
        $note = "Native Random Forest Ensemble ({{$confidencePct}}% confidence) classifies this period as {{$riskLevel}}. Projected 7-day average glucose is {{$pred7dGlucose}} mg/dL (est. eHbA1c {{$pred7dEhba1c}}%). Key drivers: {{$driverSummary}}.";

        if (!$hasGlucoseLogs) {{
            $glucoseInsights = [
                "No blood glucose readings logged in this period yet — record fasting and post-meal checks to track trends.",
                "Random Forest baseline forecast is {{$pred7dGlucose}} mg/dL (est. eHbA1c {{$pred7dEhba1c}}%) once regular readings begin.",
            ];
        }} elseif ($avgGlucose < 70.0) {{
            $glucoseInsights = [
                "Your blood glucose is low (" . round($avgGlucose) . " mg/dL avg) — treat lows promptly and consult your doctor.",
                "Random Forest forecasts {{$pred7dGlucose}} mg/dL over the next 7 days; avoid skipping meals.",
            ];
        }} elseif ($avgGlucose <= 130.0 && $glucoseStd <= 30.0 && $highSpikes < 3) {{
            $glucoseInsights = [
                "Your blood glucose level is alright (" . round($avgGlucose) . " mg/dL avg, " . round($timeInTarget) . "% in target) — you can maintain this routine.",
                "Random Forest forecasts a steady 7-day average of {{$pred7dGlucose}} mg/dL (est. eHbA1c {{$pred7dEhba1c}}%).",
            ];
        }} else {{
            $glucoseInsights = [
                "Your blood glucose is elevated (" . round($avgGlucose) . " mg/dL avg, " . (int) $highSpikes . " spikes >180 mg/dL) — tighter control is needed.",
                "Random Forest projects {{$pred7dGlucose}} mg/dL over the next 7 days (SD " . round($glucoseStd, 1) . " mg/dL); review meal & medication timing.",
            ];
        }}

        if ($medAdherence >= 80.0) {{
            $medicationInsights = [
                "Your medication adherence is good (" . round($medAdherence) . "% taken) — keep taking doses on schedule.",
                "Consistent dosing is actively helping keep your 7-day glucose forecast stable.",
            ];
        }} else {{
            $medicationInsights = [
                "Your medication adherence is low (" . round($medAdherence) . "% taken, below 80% target) — missed doses are raising your risk.",
                "Set daily reminders to improve adherence and lower your projected 7-day glucose.",
            ];
        }}

        if ($highCarbMeals < 2 && $avgDailyCarbs <= 180.0) {{
            $dietInsights = [
                "Your carbohydrate intake is well balanced (avg " . round($avgDailyCarbs) . "g/day) — you can maintain this diet.",
                "Low frequency of high-carb meals (" . (int) $highCarbMeals . " meals >60g) supports steady post-meal glucose.",
            ];
        }} else {{
            $dietInsights = [
                "Your carbohydrate intake is high (avg " . round($avgDailyCarbs) . "g/day, " . (int) $highCarbMeals . " meals >60g) — reduce refined carbs.",
                "Swapping high-carb portions for high-fiber vegetables can reduce post-meal glucose spikes.",
            ];
        }}

        if ($totalActiveMins >= 60.0) {{
            $activityInsights = [
                "Your physical activity is good (" . round($totalActiveMins) . " mins logged) — keep up this active routine.",
                "Regular movement is improving insulin sensitivity and supporting your 7-day forecast.",
            ];
        }} else {{
            $activityInsights = [
                "Your physical activity is low (" . round($totalActiveMins) . " mins logged) — aim for at least 150 mins/week.",
                "Adding a 15–20 minute walk after meals can help bring down elevated glucose.",
            ];
        }}

        return [
            "algorithm" => "Native Random Forest Ensemble ({n_trees} Trees)",
            "dataset_sources" => [
                "indian_foods" => self::DATASET_INDIAN_FOODS,
                "compendium_activities" => self::DATASET_COMPENDIUM_ACTIVITIES,
                "diabetes_meds" => self::DATASET_DIABETES_MEDS,
                "training_samples" => self::MODEL_SAMPLES,
            ],
            "risk_level" => $riskLevel,
            "risk_confidence_pct" => $confidencePct,
            "predicted_7d_avg_glucose" => $pred7dGlucose,
            "predicted_7d_ehba1c" => $pred7dEhba1c,
            "key_drivers" => $keyDrivers,
            "activity_insights" => [
                "glucose" => $glucoseInsights,
                "medication" => $medicationInsights,
                "diet" => $dietInsights,
                "activity" => $activityInsights,
            ],
            "clinical_assessment_note" => $note,
        ];
    }}

{chr(10).join(clf_methods)}

{chr(10).join(reg_methods)}
}}
"""


def main() -> None:
    repo_root = Path(__file__).resolve().parent.parent
    datasets = load_clinical_datasets(repo_root)
    food_df = datasets["food_df"]
    act_df = datasets["act_df"]
    diab_meds_count = int(datasets["diab_meds_count"])

    df = generate_dataset_grounded_cohort(
        food_df=food_df,
        act_df=act_df,
        diab_meds_count=diab_meds_count,
        n_samples=3500,
        seed=42,
    )
    X = df[FEATURE_NAMES]
    y_cls = df["risk_class"]
    y_reg = df["next_7d_avg_glucose"]

    X_train, X_test, y_cls_train, y_cls_test, y_reg_train, y_reg_test = train_test_split(
        X, y_cls, y_reg, test_size=0.2, random_state=42, stratify=y_cls
    )

    clf = RandomForestClassifier(
        n_estimators=100,
        max_depth=7,
        class_weight="balanced",
        random_state=42,
    )
    clf.fit(X_train, y_cls_train)

    reg = RandomForestRegressor(
        n_estimators=100,
        max_depth=7,
        random_state=42,
    )
    reg.fit(X_train, y_reg_train)

    cls_acc = clf.score(X_test, y_cls_test)
    reg_r2 = reg.score(X_test, y_reg_test)

    php_code = build_php_class(
        clf,
        reg,
        meta={
            "n_samples": len(df),
            "n_foods": len(food_df),
            "n_activities": len(act_df),
            "diab_meds_count": diab_meds_count,
            "cls_acc": cls_acc,
            "reg_r2": reg_r2,
        },
    )
    out_path = Path(__file__).resolve().parent / "RandomForestPredictor.php"
    out_path.write_text(php_code, encoding="utf-8")
    print(
        f"Loaded datasets -> Indian Foods: {len(food_df)} dishes | Compendium Activities: {len(act_df)} | Diabetes Meds: {diab_meds_count}\n"
        f"Generated {out_path} ({len(df)} samples: {len(X_train)} train / {len(X_test)} test) | "
        f"Classifier Acc: {cls_acc:.3f} | Regressor R2: {reg_r2:.3f}"
    )


if __name__ == "__main__":
    main()
