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


def generate_synthetic_cohort(n_samples: int = 2500, seed: int = 42) -> pd.DataFrame:
    rng = np.random.default_rng(seed)
    control = rng.beta(2.2, 2.0, size=n_samples)

    avg_glucose = np.clip(215.0 - control * 105.0 + rng.normal(0, 14.0, n_samples), 68.0, 320.0)
    glucose_std = np.clip(58.0 - control * 36.0 + rng.normal(0, 7.0, n_samples), 6.0, 95.0)
    time_in_target_pct = np.clip(control * 82.0 + 10.0 + rng.normal(0, 8.0, n_samples), 0.0, 100.0)
    high_spike_count = np.clip(
        np.round((1.0 - control) * 14.0 + rng.normal(0, 2.0, n_samples)), 0, 35
    ).astype(int)
    med_adherence_pct = np.clip(control * 75.0 + 20.0 + rng.normal(0, 10.0, n_samples), 0.0, 100.0)
    avg_daily_carbs = np.clip(235.0 - control * 95.0 + rng.normal(0, 22.0, n_samples), 45.0, 380.0)
    high_carb_meals_count = np.clip(
        np.round((1.0 - control) * 10.0 + rng.normal(0, 1.8, n_samples)), 0, 25
    ).astype(int)
    total_active_mins = np.clip(control * 210.0 + 15.0 + rng.normal(0, 30.0, n_samples), 0.0, 420.0)
    bmi = np.clip(31.5 - control * 8.0 + rng.normal(0, 2.8, n_samples), 16.0, 46.0)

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
        - 0.12 * (med_adherence_pct - 70.0)
        - 0.05 * (total_active_mins - 90.0)
        + 0.08 * (avg_daily_carbs - 150.0)
        + 0.15 * (glucose_std - 25.0)
        + rng.normal(0, 5.5, n_samples),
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


def build_php_class(clf: RandomForestClassifier, reg: RandomForestRegressor) -> str:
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
 * Zero external dependencies — executes directly inside PHP.
 */
class RandomForestPredictor
{{
    private const RISK_LABELS = [
        0 => "Low Glycemic Risk • Optimal Control",
        1 => "Moderate Glycemic Risk • Actionable Variance",
        2 => "High Glycemic Risk • Clinical Review Recommended",
    ];

    public function predict(array $features): array
    {{
        $avgGlucose = (float) ($features["avg_glucose"] ?? 120.0);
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

        if ($avgGlucose < 70.0) {{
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
    df = generate_synthetic_cohort(n_samples=2500, seed=42)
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

    php_code = build_php_class(clf, reg)
    out_path = Path(__file__).resolve().parent / "RandomForestPredictor.php"
    out_path.write_text(php_code, encoding="utf-8")
    print(f"Generated {out_path} | Classifier Acc: {cls_acc:.3f} | Regressor R2: {reg_r2:.3f}")


if __name__ == "__main__":
    main()
