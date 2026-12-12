<?php
require_once __DIR__ . '/PreMealSpikePredictor.php';

/**
 * Extracts a numeric float from raw JSON/VLM values (handles strings like "28g" or "180 kcal").
 */
function parsePreMealFloat($val, float $default = 0.0): float {
    if ($val === null || $val === "") {
        return $default;
    }
    if (is_numeric($val)) {
        return (float) $val;
    }
    if (is_string($val) && preg_match('/[-+]?[0-9]*\.?[0-9]+/', $val, $m)) {
        return (float) $m[0];
    }
    return $default;
}

/**
 * Validates and refines GI tier (1 = Low, 2 = Medium, 3 = High) from dish keywords and macro fiber ratio.
 */
function inferGlycemicTier(string $foodItems, float $netCarbsG, float $fiberG, ?int $modelGiTier = null): int {
    $lower = strtolower($foodItems);

    $highGiKeywords = [
        'white rice', 'biryani', 'pulao', 'naan', 'maida', 'parotta', 'paratha',
        'bhatura', 'poori', 'puri', 'potato', 'aloo', 'french fries', 'jalebi',
        'gulab jamun', 'laddu', 'halwa', 'payasam', 'kheer', 'cake', 'pastry',
        'white bread', 'noodles', 'sweet', 'dessert', 'sugar', 'juice', 'soda', 'cola'
    ];
    $lowGiCarbMatrixKeywords = [
        'ragi', 'millet', 'kambu', 'thinai', 'jowar', 'bajra', 'oats', 'quinoa',
        'sprout', 'moong', 'sundal', 'chana', 'chickpea', 'salad', 'soup',
        'broccoli', 'bhindi', 'palak', 'spinach', 'greens', 'almond', 'walnut'
    ];
    $lowGiProteinKeywords = [
        'egg', 'omelette', 'boiled egg', 'paneer', 'chicken', 'fish', 'tofu',
        'buttermilk', 'curd', 'yogurt', 'raita'
    ];

    $hasHighGi = false;
    foreach ($highGiKeywords as $kw) {
        if (strpos($lower, $kw) !== false) {
            $hasHighGi = true;
            break;
        }
    }

    $hasLowGiCarbMatrix = false;
    foreach ($lowGiCarbMatrixKeywords as $kw) {
        if (strpos($lower, $kw) !== false) {
            $hasLowGiCarbMatrix = true;
            break;
        }
    }

    $hasLowGiProtein = false;
    foreach ($lowGiProteinKeywords as $kw) {
        if (strpos($lower, $kw) !== false) {
            $hasLowGiProtein = true;
            break;
        }
    }

    $totalCarbs = $netCarbsG + $fiberG;
    $fiberRatio = ($totalCarbs > 1.0) ? ($fiberG / $totalCarbs) : 0.0;

    if ($netCarbsG <= 8.0 && !$hasHighGi) {
        return 1;
    }
    if ($hasHighGi && !$hasLowGiCarbMatrix) {
        if ($netCarbsG >= 45.0 && $fiberRatio < 0.25) {
            return 3;
        }
        if ($netCarbsG >= 22.0) {
            return ($fiberRatio >= 0.28) ? 2 : 3;
        }
    }
    if (($hasLowGiCarbMatrix || $hasLowGiProtein) && !$hasHighGi && $netCarbsG <= 34.0) {
        return 1;
    }

    if ($modelGiTier !== null && $modelGiTier >= 1 && $modelGiTier <= 3) {
        if ($modelGiTier === 3 && $fiberRatio >= 0.28 && $netCarbsG < 40.0) {
            return 2;
        }
        if ($modelGiTier === 1 && $netCarbsG > 60.0) {
            return 2;
        }
        return $modelGiTier;
    }

    if ($netCarbsG > 55.0) {
        return 3;
    }
    if ($netCarbsG > 25.0) {
        return 2;
    }
    return 1;
}

/**
 * Calibrates raw VLM nutrition JSON so carbs, fiber, net carbs, calories, and GI tier stay consistent.
 */
function calibrateVisionMacros(array $parsed): array {
    $foodItems = trim((string) ($parsed["food_items"] ?? "Detected Meal"));
    if ($foodItems === "") {
        $foodItems = "Detected Meal";
    }

    $carbsG = max(0.0, parsePreMealFloat($parsed["carbs_g"] ?? 0));
    $fiberG = max(0.0, parsePreMealFloat($parsed["fiber_g"] ?? 0));
    $proteinG = max(0.0, parsePreMealFloat($parsed["protein_g"] ?? 0));
    $fatG = max(0.0, parsePreMealFloat($parsed["fat_g"] ?? 0));
    $calories = max(0.0, parsePreMealFloat($parsed["calories"] ?? 0));

    $rawNetCarbs = isset($parsed["net_carbs_g"]) ? max(0.0, parsePreMealFloat($parsed["net_carbs_g"])) : null;

    if ($fiberG > $carbsG && $carbsG > 0.0) {
        $fiberG = round($carbsG * 0.35, 1);
    }

    $netCarbsG = ($carbsG > 0.0)
        ? round(max(0.0, $carbsG - $fiberG), 1)
        : round($rawNetCarbs ?? 0.0, 1);

    // Atwater energy check: 4 kcal/g carbs & protein, 9 kcal/g fat
    $atwaterKcal = (4.0 * $carbsG) + (4.0 * $proteinG) + (9.0 * $fatG);
    if ($atwaterKcal > 10.0) {
        if ($calories <= 0.0 || $calories < ($atwaterKcal * 0.45) || $calories > ($atwaterKcal * 2.2)) {
            $calories = round($atwaterKcal, 0);
        }
    }

    $rawGi = isset($parsed["gi_tier"]) ? (int) parsePreMealFloat($parsed["gi_tier"], 2) : null;
    $giTier = inferGlycemicTier($foodItems, $netCarbsG, $fiberG, $rawGi);

    $swap = trim((string) ($parsed["desi_plate_swap"] ?? ""));
    if (strlen($swap) < 8) {
        if ($giTier === 3 || $netCarbsG >= 55.0) {
            $swap = "Start with cucumber salad, cut refined starch by 25%, add dal or paneer.";
        } elseif ($giTier === 2) {
            $swap = "Pair with extra poriyal or greens & buttermilk to slow glucose rise.";
        } else {
            $swap = "Balanced plate! Eat veggies/protein first for steady post-meal sugar.";
        }
    }

    return [
        "is_food" => true,
        "food_items" => $foodItems,
        "calories" => round($calories, 0),
        "carbs_g" => round($carbsG, 1),
        "fiber_g" => round($fiberG, 1),
        "net_carbs_g" => round($netCarbsG, 1),
        "protein_g" => round($proteinG, 1),
        "fat_g" => round($fatG, 1),
        "gi_tier" => $giTier,
        "desi_plate_swap" => $swap,
    ];
}

/**
 * Loads patient baseline glucose, BMI, weight, and active medication state from MySQL.
 */
function fetchUserClinicalTelemetry(PDO $pdo, int $userId): array {
    $weightKg = 68.0;
    $heightCm = 168.0;
    $profileCurrentGlucose = null;

    $uStmt = $pdo->prepare(
        "SELECT height_cm, weight_kg, current_glucose_mg_dl FROM users WHERE id = :id LIMIT 1"
    );
    $uStmt->execute([":id" => $userId]);
    $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);
    if ($userRow) {
        if (!empty($userRow["weight_kg"]) && (float) $userRow["weight_kg"] > 20) {
            $weightKg = (float) $userRow["weight_kg"];
        }
        if (!empty($userRow["height_cm"]) && (float) $userRow["height_cm"] > 80) {
            $heightCm = (float) $userRow["height_cm"];
        }
        if (!empty($userRow["current_glucose_mg_dl"]) && (float) $userRow["current_glucose_mg_dl"] > 40) {
            $profileCurrentGlucose = (float) $userRow["current_glucose_mg_dl"];
        }
    }

    $bmi = round($weightKg / (($heightCm / 100.0) * ($heightCm / 100.0)), 1);
    $bmi = max(16.0, min(44.0, $bmi));

    // Latest reading within last 4h -> else 7-day average -> else user's current_glucose_mg_dl -> else 120.0
    $baselineGlucose = 120.0;
    $baselineSource = "clinical_default";

    $gRecentStmt = $pdo->prepare(
        "SELECT glucose_value FROM glucose_readings
         WHERE user_id = :id
           AND CONCAT(reading_date, ' ', COALESCE(reading_time, '00:00:00')) >= DATE_SUB(NOW(), INTERVAL 4 HOUR)
         ORDER BY reading_date DESC, reading_time DESC, id DESC
         LIMIT 1"
    );
    $gRecentStmt->execute([":id" => $userId]);
    $recentGlucose = $gRecentStmt->fetchColumn();

    if ($recentGlucose !== false && $recentGlucose !== null) {
        $baselineGlucose = (float) $recentGlucose;
        $baselineSource = "recent_4h_reading";
    } else {
        $gAvgStmt = $pdo->prepare(
            "SELECT AVG(glucose_value) FROM glucose_readings
             WHERE user_id = :id AND reading_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)"
        );
        $gAvgStmt->execute([":id" => $userId]);
        $avgGlucose = $gAvgStmt->fetchColumn();
        if ($avgGlucose !== false && $avgGlucose !== null) {
            $baselineGlucose = round((float) $avgGlucose, 1);
            $baselineSource = "7d_average";
        } elseif ($profileCurrentGlucose !== null) {
            $baselineGlucose = round($profileCurrentGlucose, 1);
            $baselineSource = "profile_current_glucose";
        }
    }

    // Active medication taken within today/recent window (instead of stale lifelong rows)
    $medTaken = 0;
    try {
        $mStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM medications
             WHERE user_id = :id
               AND COALESCE(is_active, 1) = 1
               AND LOWER(COALESCE(status, '')) = 'taken'
               AND reminder_date >= DATE_SUB(CURDATE(), INTERVAL 1 DAY)"
        );
        $mStmt->execute([":id" => $userId]);
        $medTaken = ((int) $mStmt->fetchColumn() > 0) ? 1 : 0;
    } catch (PDOException $e) {
        $mFallbackStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM medications
             WHERE user_id = :id AND LOWER(COALESCE(status, '')) = 'taken' AND reminder_date >= DATE_SUB(CURDATE(), INTERVAL 1 DAY)"
        );
        $mFallbackStmt->execute([":id" => $userId]);
        $medTaken = ((int) $mFallbackStmt->fetchColumn() > 0) ? 1 : 0;
    }

    return [
        "baseline_glucose" => $baselineGlucose,
        "baseline_source" => $baselineSource,
        "med_taken" => $medTaken,
        "bmi" => $bmi,
        "weight_kg" => $weightKg,
    ];
}

/**
 * Executes trained Random Forest simulation using personalized clinical telemetry and meal macros.
 */
function runPreMealSimulationForUser(PDO $pdo, int $userId, array $macros): array {
    $netCarbsG = max(0.0, (float) ($macros["net_carbs_g"] ?? 0.0));
    $proteinG = max(0.0, (float) ($macros["protein_g"] ?? 0.0));
    $fatG = max(0.0, (float) ($macros["fat_g"] ?? 0.0));
    $giTier = max(1, min(3, (int) ($macros["gi_tier"] ?? ($netCarbsG > 55.0 ? 3 : ($netCarbsG > 25.0 ? 2 : 1)))));

    $clinical = fetchUserClinicalTelemetry($pdo, $userId);

    $predictor = new PreMealSpikePredictor();
    $telemetry = [
        "baseline_glucose" => $clinical["baseline_glucose"],
        "net_carbs_g" => $netCarbsG,
        "protein_g" => $proteinG,
        "fat_g" => $fatG,
        "gi_tier" => $giTier,
        "med_taken" => $clinical["med_taken"],
        "bmi" => $clinical["bmi"],
    ];

    $simulation = $predictor->simulateMealAndWalkBalance($telemetry, (float) $clinical["weight_kg"]);

    return [
        "user_id" => $userId,
        "meal_macros" => [
            "net_carbs_g" => round($netCarbsG, 1),
            "protein_g" => round($proteinG, 1),
            "fat_g" => round($fatG, 1),
            "gi_tier" => $giTier,
        ],
        "patient_telemetry" => [
            "baseline_glucose" => $clinical["baseline_glucose"],
            "baseline_source" => $clinical["baseline_source"],
            "med_taken" => $clinical["med_taken"],
            "bmi" => $clinical["bmi"],
            "weight_kg" => $clinical["weight_kg"],
        ],
        "simulation" => $simulation,
    ];
}
