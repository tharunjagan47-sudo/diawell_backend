<?php
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/PreMealSpikePredictor.php';

$method = $_SERVER["REQUEST_METHOD"] ?? "POST";
if ($method !== "POST" && $method !== "GET") {
    respond(false, "Method not allowed. Use POST or GET.", 405);
}

$data = getRequestData();
$userId = getUserId($data);
if (!$userId) {
    respond(false, "Authentication required. Please provide user_id.", 401);
}

$netCarbsG = (float) ($data["net_carbs_g"] ?? $_GET["net_carbs_g"] ?? 30.0);
$proteinG = (float) ($data["protein_g"] ?? $_GET["protein_g"] ?? 10.0);
$fatG = (float) ($data["fat_g"] ?? $_GET["fat_g"] ?? 8.0);
$giTier = (int) ($data["gi_tier"] ?? $_GET["gi_tier"] ?? 2);
$giTier = max(1, min(3, $giTier));

try {
    // 1. Read-only user profile (BMI & weight)
    $uStmt = $pdo->prepare("SELECT height_cm, weight_kg FROM users WHERE id = :id LIMIT 1");
    $uStmt->execute([":id" => $userId]);
    $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);

    $heightCm = (float) ($userRow["height_cm"] ?? 0);
    $weightKg = (float) ($userRow["weight_kg"] ?? 65.0);
    if ($weightKg <= 0) {
        $weightKg = 65.0;
    }
    $bmi = ($heightCm > 0 && $weightKg > 0) ? round($weightKg / pow($heightCm / 100.0, 2), 1) : 24.0;

    // 2. Read-only baseline_glucose: latest within 4 hours, fallback to 7-day pre-meal avg, or 120.0
    $gRecentStmt = $pdo->prepare(
        "SELECT glucose_value FROM glucose_readings
         WHERE user_id = :id
           AND CONCAT(reading_date, ' ', COALESCE(reading_time, '00:00:00')) >= DATE_SUB(NOW(), INTERVAL 4 HOUR)
         ORDER BY reading_date DESC, reading_time DESC, id DESC
         LIMIT 1"
    );
    $gRecentStmt->execute([":id" => $userId]);
    $recentVal = $gRecentStmt->fetchColumn();

    if ($recentVal !== false && $recentVal !== null) {
        $baselineGlucose = (float) $recentVal;
    } else {
        $gAvgStmt = $pdo->prepare(
            "SELECT AVG(glucose_value) FROM glucose_readings
             WHERE user_id = :id AND reading_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)"
        );
        $gAvgStmt->execute([":id" => $userId]);
        $avgVal = $gAvgStmt->fetchColumn();
        $baselineGlucose = ($avgVal !== false && $avgVal !== null) ? round((float) $avgVal, 1) : 120.0;
    }

    // 3. Read-only med_taken: 1 if at least one scheduled dose today is Taken, else 0
    $mStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM medications
         WHERE user_id = :id AND LOWER(COALESCE(status, '')) = 'taken'"
    );
    $mStmt->execute([":id" => $userId]);
    $medTaken = ((int) $mStmt->fetchColumn() > 0) ? 1 : 0;

    $predictor = new PreMealSpikePredictor();
    $simulation = $predictor->simulateMealAndWalkBalance([
        "baseline_glucose" => $baselineGlucose,
        "net_carbs_g" => $netCarbsG,
        "protein_g" => $proteinG,
        "fat_g" => $fatG,
        "gi_tier" => $giTier,
        "med_taken" => $medTaken,
        "bmi" => $bmi,
    ], $weightKg);

    respond(true, "Pre-meal spike simulation completed.", 200, [
        "user_id" => (int) $userId,
        "inputs" => [
            "baseline_glucose" => $baselineGlucose,
            "net_carbs_g" => $netCarbsG,
            "protein_g" => $proteinG,
            "fat_g" => $fatG,
            "gi_tier" => $giTier,
            "med_taken" => $medTaken,
            "bmi" => $bmi,
            "weight_kg" => $weightKg,
        ],
        "simulation" => $simulation,
    ]);
} catch (PDOException $e) {
    error_log("Pre-meal simulate error: " . $e->getMessage());
    respond(false, "Database error running pre-meal simulation.", 500);
}
