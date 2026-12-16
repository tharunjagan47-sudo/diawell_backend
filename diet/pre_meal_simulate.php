<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
if (($_SERVER["REQUEST_METHOD"] ?? "") === "OPTIONS") {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/pre_meal_helper.php';

$method = $_SERVER["REQUEST_METHOD"] ?? "GET";
if ($method !== "POST" && $method !== "GET") {
    respond(false, "Method not allowed. Use POST or GET.", 405);
}

$rawInput = json_decode(file_get_contents("php://input"), true);
if (!is_array($rawInput)) {
    $rawInput = [];
}
$data = array_merge($_GET ?? [], $_POST ?? [], $rawInput);

$userId = getUserId($data);
if ($userId === null || (int) $userId <= 0) {
    respond(false, "Authentication required. Please provide user_id.", 401);
}

$foodItems = trim((string) ($data["food_items"] ?? ""));
$invalidNames = ["not found", "unspecified", "unknown", "none", "no food", "n/a"];

// Explicit non-food guard (checked before macro guard so 422 is never masked by 400)
if (
    (isset($data["is_food"]) && ($data["is_food"] === false || $data["is_food"] === "false" || $data["is_food"] === 0 || $data["is_food"] === "0")) ||
    in_array(strtolower($foodItems), $invalidNames, true)
) {
    http_response_code(422);
    echo json_encode([
        "success" => false,
        "status" => "not_food",
        "detail" => "No edible food detected in image. Please photograph a meal, snack, or drink.",
        "message" => "No edible food detected."
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$netCarbsRaw = $data["net_carbs_g"] ?? $data["net_carbs"] ?? null;
$carbsRaw = $data["carbs_g"] ?? $data["carbs"] ?? null;
$fiberRaw = $data["fiber_g"] ?? $data["fiber"] ?? 0.0;

if ($netCarbsRaw === null && $carbsRaw !== null && is_numeric($carbsRaw)) {
    $netCarbsRaw = max(0.0, (float) $carbsRaw - max(0.0, (float) $fiberRaw));
}

$proteinG = max(0.0, parsePreMealFloat($data["protein_g"] ?? $data["protein"] ?? 0.0));
$fatG = max(0.0, parsePreMealFloat($data["fat_g"] ?? $data["fat"] ?? 0.0));
$calories = max(0.0, parsePreMealFloat($data["calories"] ?? 0.0));

if ($netCarbsRaw === null && $proteinG <= 0.0 && $fatG <= 0.0 && $calories <= 0.0) {
    respond(false, "Missing detected meal macros (net_carbs_g, protein_g, fat_g).", 400);
}

$netCarbsG = max(0.0, parsePreMealFloat($netCarbsRaw ?? 0.0));
if ($netCarbsG <= 0.0 && $proteinG <= 0.0 && $fatG <= 0.0 && $calories <= 0.0) {
    respond(false, "Detected plate contains zero countable calories or macronutrients.", 400);
}

$rawGi = isset($data["gi_tier"]) ? (int) parsePreMealFloat($data["gi_tier"], 2) : null;
$giTier = inferGlycemicTier($foodItems, $netCarbsG, max(0.0, (float) $fiberRaw), $rawGi);

try {
    $result = runPreMealSimulationForUser($pdo, (int) $userId, [
        "net_carbs_g" => $netCarbsG,
        "protein_g" => $proteinG,
        "fat_g" => $fatG,
        "gi_tier" => $giTier,
    ]);

    respond(true, "Pre-meal spike simulation completed.", 200, $result);
} catch (PDOException $e) {
    error_log("pre_meal_simulate error: " . $e->getMessage());
    respond(false, "Database error running pre-meal simulation.", 500);
}
