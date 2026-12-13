<?php
@set_time_limit(200);
@ini_set("display_errors", "0");
@ini_set("html_errors", "0");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-User-Id, ngrok-skip-browser-warning");
header("Content-Type: application/json; charset=UTF-8");

if (($_SERVER["REQUEST_METHOD"] ?? "") === "OPTIONS") {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../diet/pre_meal_http.php';

// Helper to query Ollama without relying on XAMPP Apache's php_curl extension
function queryOllama(string $endpoint, array $payload, int $timeout = 90): ?array {
    $res = preMealHttpPost(
        "http://127.0.0.1:11434" . $endpoint,
        json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        "application/json",
        $timeout
    );
    if ($res["body"] === false || $res["code"] < 200 || $res["code"] >= 300) {
        return null;
    }
    return json_decode($res["body"], true);
}

$rawInput = file_get_contents("php://input");
if (empty($rawInput)) {
    $rawInput = @file_get_contents("php://stdin");
}
$data = json_decode($rawInput, true) ?: [];

$modelName = resolveOllamaVisionModel("qwen2.5vl:3b");

// Fast Pre-Warm Endpoint Support
if (!empty($data["warmup"]) || !empty($_GET["warmup"]) || !empty($_POST["warmup"])) {
    if ($modelName === null) {
        http_response_code(200);
        echo json_encode([
            "status" => "model_missing",
            "success" => false,
            "message" => "Vision model qwen2.5vl:3b is not installed in Ollama yet."
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    $warmPayload = [
        "model" => $modelName,
        "stream" => false,
        "keep_alive" => "30m",
        "messages" => []
    ];
    $warmRes = queryOllama("/api/chat", $warmPayload, 30);
    http_response_code(200);
    echo json_encode([
        "status" => $warmRes !== null ? "warm" : "unavailable",
        "success" => $warmRes !== null,
        "model" => $modelName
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

// Vision model auto-resolved (prefers qwen2.5vl:3b)
if ($modelName === null) {
    http_response_code(502);
    echo json_encode([
        "success" => false,
        "status" => "error",
        "message" => "Ollama vision model 'qwen2.5vl:3b' is not installed yet. Run 'ollama pull qwen2.5vl:3b'."
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$tightPrompt = "Examine this image objectively and identify ONLY the actual food or beverage clearly visible. " .
    "Do NOT assume a regional cuisine or guess unseen side dishes. Be specific (e.g., '2 Scrambled Eggs & Whole Wheat Toast', 'Apple & Banana Slices', 'Chicken Biryani with Raita', 'Masala Dosa with Sambar', 'Steamed White Idlis with Chutney', 'Pepperoni Pizza Slice', 'Grilled Chicken Salad', 'Iced Coffee'). Never output vague labels like 'Food', 'Meal', or 'Dish'. " .
    "Count pieces accurately and estimate realistic total calories and macros matching the visible portion (where calories ~ protein_g*4 + carbs_g*4 + fat_g*9). " .
    "If the image shows no edible food or drink (e.g., person, room, screen, object, empty plate), set is_food=false, dish_name='Not Found', and numbers=0. " .
    "Reply ONLY strict JSON with exact keys: " .
    "is_food (boolean), " .
    "dish_name (specific visible dish name), " .
    "visible_items (comma-separated list of distinct visible items with portions), " .
    "meal_type (Breakfast, Lunch, Snack, or Dinner), " .
    "calories (integer), protein_g (integer), carbs_g (integer), fat_g (integer), fiber_g (integer), " .
    "health_score (integer 1-10 for diabetes), " .
    "health_reason (one concise diabetic tip).";

$payload = [
    "model" => $modelName,
    "messages" => [
        [
            "role" => "user",
            "content" => $tightPrompt,
            "images" => [$imageBase64]
        ]
    ],
    "format" => "json",
    "stream" => false,
    "keep_alive" => "30m",
    "options" => [
        "temperature" => 0.0,
        "repeat_penalty" => 1.1,
        "num_predict" => 220,
        "num_ctx" => 2048
    ]
];

$ollamaResponse = queryOllama("/api/chat", $payload, 180);
$rawText = trim((string) ($ollamaResponse["message"]["content"] ?? $ollamaResponse["response"] ?? ""));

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

$isFoodRaw = is_array($parsed) ? ($parsed["is_food"] ?? true) : true;
$isFood = true;
if (is_bool($isFoodRaw)) {
    $isFood = $isFoodRaw;
} elseif (is_string($isFoodRaw)) {
    $isFood = !in_array(strtolower(trim($isFoodRaw)), ["false", "0", "no"], true);
}

$dishNameLower = strtolower($dishName);
if (!$isFood
    || empty($dishName)
    || in_array($dishNameLower, ["not found", "none", "unknown", "food", "meal", "dish", "n/a"], true)) {
    http_response_code(422);
    echo json_encode([
        "success" => false,
        "is_food" => false,
        "status" => "not_food",
        "message" => "No edible food detected clearly in this photo. Please photograph an actual meal, fruit, snack, or drink.",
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

// Reconcile extreme macro vs calorie hallucinations using Atwater energy (4*P + 4*C + 9*F)
$macroCal = (4 * $protein) + (4 * $carbs) + (9 * $fat);
if ($calories > 40 && $macroCal > 0) {
    if ($macroCal > ($calories * 1.35) || $macroCal < ($calories * 0.65)) {
        $scale = $calories / $macroCal;
        $protein = max(1, intval(round($protein * $scale)));
        $carbs = max(1, intval(round($carbs * $scale)));
        $fat = max(1, intval(round($fat * $scale)));
    }
} elseif ($calories <= 40 && $macroCal > 40) {
    $calories = intval(round($macroCal));
}

$healthScore = isset($parsed["health_score"]) ? intval($parsed["health_score"]) : 7;
if (preg_match('/"health_score"\s*:\s*(\d+)/i', $cleanJson, $m)) {
    $healthScore = intval($m[1]);
}
if ($healthScore > 10) {
    $healthScore = intval(round($healthScore / 10));
}
if ($healthScore < 1) $healthScore = 1;
if ($healthScore > 10) $healthScore = 10;

$healthReason = isset($parsed["health_reason"]) ? trim($parsed["health_reason"]) : "";
if ($healthReason === "" && preg_match('/"health_reason"\s*:\s*"([^"]+)"/i', $cleanJson, $m)) {
    $healthReason = trim($m[1]);
}
if ($healthReason === "") {
    $healthReason = "$dishName with balanced portions for steady glycemic control.";
}

$subItems = [];
$seenNames = [];
if (!empty($parsed["items"]) && is_array($parsed["items"])) {
    foreach ($parsed["items"] as $it) {
        if (!is_array($it)) continue;
        $itName = trim($it["name"] ?? "");
        if ($itName === "") continue;
        $key = strtolower($itName);
        if (isset($seenNames[$key])) continue;
        $seenNames[$key] = true;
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

$visibleItemsRaw = isset($parsed["visible_items"]) ? trim((string)$parsed["visible_items"]) : "";
if ($visibleItemsRaw === "" && preg_match('/"visible_items"\s*:\s*"([^"]+)"/i', $cleanJson, $m)) {
    $visibleItemsRaw = trim($m[1]);
}
if (empty($subItems) && $visibleItemsRaw !== "") {
    $parts = array_values(array_filter(array_map('trim', explode(',', $visibleItemsRaw)), function ($v) {
        return $v !== "";
    }));
    $parts = array_slice($parts, 0, 5);
    $count = count($parts);
    if ($count > 0) {
        $weights = [];
        for ($i = 0; $i < $count; $i++) {
            $weights[] = ($i === 0) ? 2.0 : 1.0;
        }
        $wSum = array_sum($weights);
        $remCal = $calories;
        foreach ($parts as $idx => $partText) {
            $ratio = $weights[$idx] / $wSum;
            $itemCal = ($idx === $count - 1) ? max(10, $remCal) : max(10, intval(round($calories * $ratio)));
            $remCal -= $itemCal;
            $subItems[] = [
                "name" => $partText,
                "portion" => "1 serving",
                "calories" => $itemCal,
                "carbs_g" => round($carbs * $ratio, 1),
                "protein_g" => round($protein * $ratio, 1),
                "fat_g" => round($fat * $ratio, 1),
                "fiber_g" => round($fiber * $ratio, 1)
            ];
        }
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
