<?php
@ini_set("display_errors", "0");
@ini_set("html_errors", "0");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-User-Id");
header("Content-Type: application/json; charset=UTF-8");

if (($_SERVER["REQUEST_METHOD"] ?? "") === "OPTIONS") {
    http_response_code(200);
    exit;
}

// Helper to query Ollama
function queryOllama(string $endpoint, array $payload, int $timeout = 60): ?array {
    $ch = curl_init("http://127.0.0.1:11434" . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ["Content-Type: application/json"],
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        return null;
    }
    return json_decode($response, true);
}

$rawInput = file_get_contents("php://input");
if (empty($rawInput)) {
    $rawInput = @file_get_contents("php://stdin");
}
$data = json_decode($rawInput, true) ?: [];

// Fast Pre-Warm Endpoint Support
if (!empty($data["warmup"]) || !empty($_GET["warmup"]) || !empty($_POST["warmup"])) {
    $warmPayload = [
        "model" => "qwen2.5vl:3b",
        "prompt" => "",
        "keep_alive" => "30m"
    ];
    queryOllama("/api/generate", $warmPayload, 30);
    http_response_code(200);
    echo json_encode([
        "status" => "warm",
        "success" => true,
        "model" => "qwen2.5vl:3b"
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Extract base64 image from payload or multipart files
$imageBase64 = trim($data["image_base64"] ?? $data["image"] ?? $_POST["image_base64"] ?? $_POST["image"] ?? "");

if (empty($imageBase64) && !empty($_FILES["image"]["tmp_name"]) && file_exists($_FILES["image"]["tmp_name"])) {
    $imgBytes = file_get_contents($_FILES["image"]["tmp_name"]);
    if (!empty($imgBytes)) {
        $imageBase64 = base64_encode($imgBytes);
    }
}

$mealType = trim($data["meal_type"] ?? $_POST["meal_type"] ?? "Lunch");

// Clean base64 prefix if present (e.g., "data:image/jpeg;base64,...")
if (preg_match('/^data:image\/\w+;base64,/i', $imageBase64)) {
    $imageBase64 = preg_replace('/^data:image\/\w+;base64,/i', '', $imageBase64);
}
$imageBase64 = str_replace([' ', "\r", "\n"], ['+', '', ''], $imageBase64);

if (empty($imageBase64)) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "status" => "error",
        "message" => "Image data is required (image_base64)."
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Vision model: qwen2.5vl:3b (single-pass, zero model swapping)
$modelName = "qwen2.5vl:3b";

$tightPrompt = "You are an expert Indian and international clinical nutritionist analyzing a meal photo. " .
    "Carefully distinguish Indian dishes by shape, texture, and sides: " .
    "Idli (round white steamed cakes) vs Appam vs Dhokla (yellow spongy squares); " .
    "Dosa (thin crisp crepe, rolled or folded) vs Uttapam (thick savory pancake) vs Chapati/Roti (soft round wheat flatbread) vs Naan (oval tandoor bread) vs Parotta/Paratha (flaky layered) vs Poori (puffed fried bread); " .
    "Sambar (orange-brown lentil-veg stew) vs Rasam (thin pepper-tomato soup) vs Dal (yellow lentils) vs Curry/Masala gravy; " .
    "Biryani (spiced long-grain rice with meat/egg/veg) vs Curd Rice vs Pongal vs Upma vs Poha; " .
    "Vada (donut-shaped fritter) vs Samosa vs Pakora. " .
    "Identify ALL visible foods and realistic portion sizes, and compute realistic nutrition totals. " .
    "Return ONLY valid JSON with keys: " .
    "dish_name (string), meal_type (Breakfast|Lunch|Snack|Dinner), calories (int), protein_g (int), carbs_g (int), fat_g (int), fiber_g (int), " .
    "health_score (int 1-10 for diabetes), health_reason (short 1-line diabetic advice), " .
    "items (array of {name: string, portion: string, calories: int, carbs_g: float, protein_g: float, fat_g: float, fiber_g: float}).";

$payload = [
    "model" => $modelName,
    "prompt" => $tightPrompt,
    "images" => [$imageBase64],
    "format" => "json",
    "stream" => false,
    "keep_alive" => "30m",
    "options" => [
        "temperature" => 0.1,
        "num_predict" => 420,
        "num_ctx" => 2048
    ]
];

$ollamaResponse = queryOllama("/api/generate", $payload, 90);
$rawText = trim($ollamaResponse["response"] ?? "");

if (empty($rawText)) {
    http_response_code(502);
    echo json_encode([
        "success" => false,
        "status" => "error",
        "message" => "Vision model ($modelName) failed to generate response."
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$cleanJson = preg_replace('/^```(?:json)?\s*/i', '', $rawText);
$cleanJson = preg_replace('/\s*```$/', '', $cleanJson);
$cleanJson = trim($cleanJson);

$parsed = json_decode($cleanJson, true);
if (!is_array($parsed) || empty($parsed["dish_name"])) {
    // Repair dangling JSON if num_predict capped output before array/object closed
    if (preg_match('/\{[\s\S]*"dish_name"\s*:/i', $cleanJson)) {
        $repaired = preg_replace('/,\s*\{[^}]*$/', '', $cleanJson);
        $repaired = rtrim($repaired, " ,\r\n\t");
        if (substr($repaired, -1) !== ']' && strpos($repaired, '"items"') !== false) {
            $repaired .= ']';
        }
        if (substr($repaired, -1) !== '}') {
            $repaired .= '}';
        }
        $parsed = json_decode($repaired, true);
    }
}

// Regex fallback for individual keys if JSON is still incomplete
$dishName = "";
if (is_array($parsed) && !empty($parsed["dish_name"])) {
    $dishName = trim($parsed["dish_name"]);
} elseif (preg_match('/"dish_name"\s*:\s*"([^"]+)"/i', $cleanJson, $m)) {
    $dishName = trim($m[1]);
}

if (empty($dishName)) {
    http_response_code(502);
    echo json_encode([
        "success" => false,
        "status" => "error",
        "message" => "Unable to parse food identification from model response.",
        "raw_response" => $rawText
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$calories = isset($parsed["calories"]) ? intval($parsed["calories"]) : 0;
if ($calories === 0 && preg_match('/"calories"\s*:\s*(\d+)/i', $cleanJson, $m)) {
    $calories = intval($m[1]);
}

$protein = isset($parsed["protein_g"]) ? intval($parsed["protein_g"]) : 0;
if ($protein === 0 && preg_match('/"protein_g"\s*:\s*(\d+)/i', $cleanJson, $m)) {
    $protein = intval($m[1]);
}

$carbs = isset($parsed["carbs_g"]) ? intval($parsed["carbs_g"]) : 0;
if ($carbs === 0 && preg_match('/"carbs_g"\s*:\s*(\d+)/i', $cleanJson, $m)) {
    $carbs = intval($m[1]);
}

$fat = isset($parsed["fat_g"]) ? intval($parsed["fat_g"]) : 0;
if ($fat === 0 && preg_match('/"fat_g"\s*:\s*(\d+)/i', $cleanJson, $m)) {
    $fat = intval($m[1]);
}

$fiber = isset($parsed["fiber_g"]) ? intval($parsed["fiber_g"]) : 0;
if ($fiber === 0 && preg_match('/"fiber_g"\s*:\s*(\d+)/i', $cleanJson, $m)) {
    $fiber = intval($m[1]);
}

$modelMealType = isset($parsed["meal_type"]) ? trim((string)$parsed["meal_type"]) : "";
if (in_array($modelMealType, ["Breakfast", "Lunch", "Snack", "Dinner"], true)) {
    $mealType = $modelMealType;
}

// Calibrate missing/zero macros using verified Indian food nutrition reference
if ($calories <= 20 || ($carbs === 0 && $protein === 0 && $fat === 0)) {
    $dl = strtolower($dishName);
    $ref = [260, 10, 36, 7, 5, 8]; // [cal, prot, carbs, fat, fiber, score]
    if (strpos($dl, "idli") !== false) $ref = [220, 8, 36, 4, 5, 9];
    elseif (strpos($dl, "masala dosa") !== false) $ref = [350, 8, 46, 14, 4, 7];
    elseif (strpos($dl, "dosa") !== false || strpos($dl, "uttapam") !== false) $ref = [260, 8, 38, 7, 4, 8];
    elseif (strpos($dl, "chapati") !== false || strpos($dl, "roti") !== false || strpos($dl, "phulka") !== false) $ref = [280, 10, 40, 7, 7, 9];
    elseif (strpos($dl, "parotta") !== false || strpos($dl, "paratha") !== false || strpos($dl, "naan") !== false) $ref = [380, 9, 48, 16, 4, 6];
    elseif (strpos($dl, "poori") !== false || strpos($dl, "puri") !== false) $ref = [420, 9, 48, 20, 4, 6];
    elseif (strpos($dl, "biryani") !== false) $ref = [480, 22, 54, 18, 4, 6];
    elseif (strpos($dl, "pongal") !== false) $ref = [310, 9, 44, 10, 4, 7];
    elseif (strpos($dl, "upma") !== false || strpos($dl, "poha") !== false) $ref = [240, 7, 36, 6, 5, 8];
    elseif (strpos($dl, "khichdi") !== false) $ref = [260, 11, 38, 5, 7, 9];
    elseif (strpos($dl, "vada") !== false || strpos($dl, "samosa") !== false || strpos($dl, "pakora") !== false) $ref = [290, 7, 32, 15, 4, 5];
    elseif (strpos($dl, "paneer") !== false) $ref = [340, 18, 14, 22, 3, 8];
    elseif (strpos($dl, "curd rice") !== false) $ref = [250, 7, 40, 6, 2, 7];
    elseif (strpos($dl, "rice") !== false || strpos($dl, "sambar") !== false || strpos($dl, "thali") !== false) $ref = [340, 12, 48, 8, 7, 8];
    elseif (strpos($dl, "salad") !== false || strpos($dl, "sundal") !== false) $ref = [160, 10, 20, 3, 7, 9];
    elseif (strpos($dl, "coffee") !== false || strpos($dl, "tea") !== false || strpos($dl, "chai") !== false) $ref = [70, 3, 8, 2, 0, 8];

    if ($calories <= 20) $calories = $ref[0];
    if ($protein === 0) $protein = $ref[1];
    if ($carbs === 0) $carbs = $ref[2];
    if ($fat === 0) $fat = $ref[3];
    if ($fiber === 0) $fiber = $ref[4];
}

$healthScore = isset($parsed["health_score"]) ? intval($parsed["health_score"]) : 7;
if (preg_match('/"health_score"\s*:\s*(\d+)/i', $cleanJson, $m)) {
    $healthScore = intval($m[1]);
}
if ($healthScore < 1) $healthScore = 1;
if ($healthScore > 10) $healthScore = 10;

$healthReason = isset($parsed["health_reason"]) ? trim($parsed["health_reason"]) : "";
if ($healthReason === "" && preg_match('/"health_reason"\s*:\s*"([^"]+)"/i', $cleanJson, $m)) {
    $healthReason = trim($m[1]);
}
if ($healthReason === "") {
    $healthReason = "$dishName prepared with moderate glycemic impact.";
}

$subItems = [];
if (!empty($parsed["items"]) && is_array($parsed["items"])) {
    foreach ($parsed["items"] as $it) {
        if (!is_array($it)) continue;
        $itName = trim($it["name"] ?? "");
        if ($itName === "") continue;
        $subItems[] = [
            "name" => $itName,
            "portion" => trim($it["portion"] ?? "1 serving"),
            "calories" => intval($it["calories"] ?? 0),
            "carbs_g" => floatval($it["carbs_g"] ?? 0),
            "protein_g" => floatval($it["protein_g"] ?? 0),
            "fat_g" => floatval($it["fat_g"] ?? 0),
            "fiber_g" => floatval($it["fiber_g"] ?? 0)
        ];
    }
}

if (empty($subItems)) {
    $subItems[] = [
        "name" => $dishName,
        "portion" => "1 serving",
        "calories" => $calories,
        "carbs_g" => floatval($carbs),
        "protein_g" => floatval($protein),
        "fat_g" => floatval($fat),
        "fiber_g" => floatval($fiber)
    ];
}

$outputData = [
    "dish_name" => $dishName,
    "visual_description" => "$dishName ($calories kcal)",
    "meal_type" => $mealType,
    "calories" => $calories,
    "protein_g" => $protein,
    "carbs_g" => $carbs,
    "fat_g" => $fat,
    "fiber_g" => $fiber,
    "health_score" => $healthScore,
    "health_reason" => $healthReason,
    "items" => $subItems
];

http_response_code(200);
echo json_encode([
    "success" => true,
    "status" => "success",
    "vision_model" => $modelName,
    "text_model" => $modelName,
    "data" => $outputData,
    "dish_name" => $dishName,
    "calories" => $calories,
    "protein_g" => $protein,
    "carbs_g" => $carbs,
    "fat_g" => $fat,
    "fiber_g" => $fiber,
    "health_score" => $healthScore,
    "health_reason" => $healthReason,
    "items" => $subItems
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
