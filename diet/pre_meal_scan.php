<?php
@set_time_limit(200);
require_once __DIR__ . '/pre_meal_http.php';
require_once __DIR__ . '/pre_meal_helper.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-User-Id, ngrok-skip-browser-warning");

if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "OPTIONS") {
    http_response_code(200);
    exit;
}

if (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "POST") {
    http_response_code(405);
    echo json_encode(["detail" => "Method not allowed. Use POST."]);
    exit;
}

if (!isset($_FILES["image"]) || !is_uploaded_file($_FILES["image"]["tmp_name"])) {
    http_response_code(400);
    echo json_encode(["detail" => "Missing or invalid image upload."]);
    exit;
}

$tmpPath = $_FILES["image"]["tmp_name"];
$rawBytes = @file_get_contents($tmpPath);
if ($rawBytes === false || strlen($rawBytes) < 100) {
    http_response_code(400);
    echo json_encode(["detail" => "Uploaded image is empty or corrupted."]);
    exit;
}
if (function_exists("getimagesizefromstring") && @getimagesizefromstring($rawBytes) === false) {
    http_response_code(400);
    echo json_encode(["detail" => "Uploaded file is not a valid image (JPEG/PNG/WEBP required)."]);
    exit;
}

$rawUserId = $_POST["user_id"] ?? $_GET["user_id"] ?? ($_SERVER["HTTP_X_USER_ID"] ?? null);
$userId = is_numeric($rawUserId) && (int) $rawUserId > 0 ? (int) $rawUserId : 0;

/**
 * Attaches inline trained Random Forest simulation_data when user_id is present.
 */
function attachInlineRfSimulation(array $payload, int $userId): array {
    if ($userId <= 0 || !empty($payload["simulation_data"])) {
        return $payload;
    }
    try {
        $dbCfgPath = __DIR__ . '/../config/db_config.php';
        $diawellDbConfig = file_exists($dbCfgPath) ? (function ($p) {
            require $p;
            return $diawellDbConfig ?? [];
        })($dbCfgPath) : [];
        $host = $diawellDbConfig["host"] ?? "127.0.0.1";
        $port = $diawellDbConfig["port"] ?? 3306;
        $dbname = $diawellDbConfig["db_name"] ?? "diawell";
        $username = $diawellDbConfig["username"] ?? "root";
        $password = $diawellDbConfig["password"] ?? "";
        $charset = $diawellDbConfig["charset"] ?? "utf8mb4";

        $pdo = new PDO(
            "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}",
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $payload["simulation_data"] = runPreMealSimulationForUser($pdo, $userId, $payload);
    } catch (Throwable $e) {
        error_log("Inline pre-meal RF simulation skipped: " . $e->getMessage());
    }
    return $payload;
}

// 1. Fast non-blocking check for FastAPI vision service (port 8000): skip dead-port wait immediately
$fastApiAlive = false;
$sock = @fsockopen("127.0.0.1", 8000, $errno, $errstr, 0.08);
if (is_resource($sock)) {
    @fclose($sock);
    $fastApiAlive = true;
}

if ($fastApiAlive) {
    $fileName = basename($_FILES["image"]["name"] ?: "plate.jpg");
    $mimeType = $_FILES["image"]["type"] ?: "image/jpeg";
    if (function_exists("curl_init")) {
        $ch = curl_init("http://127.0.0.1:8000/api/vision/pre-meal-scan");
        $cfile = new CURLFile($tmpPath, $mimeType, $fileName);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ["image" => $cfile],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT => 60,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $boundary = "DiaWellBoundary" . bin2hex(random_bytes(8));
        $multipartBody = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"image\"; filename=\"{$fileName}\"\r\n"
            . "Content-Type: {$mimeType}\r\n\r\n"
            . $rawBytes . "\r\n--{$boundary}--\r\n";
        $fastRes = preMealHttpPost(
            "http://127.0.0.1:8000/api/vision/pre-meal-scan",
            $multipartBody,
            "multipart/form-data; boundary={$boundary}",
            60
        );
        $resp = $fastRes["body"];
        $httpCode = $fastRes["code"];
    }

    if ($resp !== false && $httpCode > 0) {
        $decodedFast = json_decode($resp, true);
        if ($httpCode === 200 && is_array($decodedFast)) {
            $calibrated = calibrateVisionMacros($decodedFast);
            $calibrated = attachInlineRfSimulation($calibrated, $userId);
            http_response_code(200);
            echo json_encode($calibrated, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code($httpCode);
        echo $resp;
        exit;
    }
}

// 2. Direct Ollama fallback (port 11434) with fast resolution cap (384px) & low context window
$uploadBytes = $rawBytes;
if (function_exists("imagecreatefromstring") && function_exists("getimagesize")) {
    $info = @getimagesize($tmpPath);
    $origW = is_array($info) ? (int) ($info[0] ?? 0) : 0;
    $origH = is_array($info) ? (int) ($info[1] ?? 0) : 0;
    $maxDim = max($origW, $origH);
    if ($maxDim > 384 && $origW > 0 && $origH > 0) {
        $img = @imagecreatefromstring($rawBytes);
        if ($img !== false) {
            $scale = 384.0 / $maxDim;
            $newW = max(1, (int) round($origW * $scale));
            $newH = max(1, (int) round($origH * $scale));
            $resized = imagecreatetruecolor($newW, $newH);
            imagecopyresampled($resized, $img, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            ob_start();
            imagejpeg($resized, null, 80);
            $compressed = ob_get_clean();
            imagedestroy($img);
            imagedestroy($resized);
            if ($compressed !== false && strlen($compressed) > 100) {
                $uploadBytes = $compressed;
            }
        }
    }
}

$visionModel = resolveOllamaVisionModel("qwen2.5vl:3b");
if ($visionModel === null) {
    http_response_code(502);
    echo json_encode([
        "detail" => "Ollama vision model 'qwen2.5vl:3b' is not installed on this PC. Run 'ollama pull qwen2.5vl:3b' to enable plate photo scanning."
    ]);
    exit;
}

$imgB64 = base64_encode($uploadBytes);
$prompt = "Identify ONLY the actual edible food or drink clearly visible in this image and realistic portion macros. Do NOT guess unseen items or force any cuisine. If not edible food/drink (person, hand, object, document, empty plate), set is_food=false, food_items='Not Found', and numbers=0. Keep desi_plate_swap under 12 words. Reply ONLY strict JSON with keys: is_food, food_items, calories, carbs_g, fiber_g, net_carbs_g, protein_g, fat_g, gi_tier (1|2|3), desi_plate_swap.";

$ollamaPayload = json_encode([
    "model" => $visionModel,
    "format" => "json",
    "stream" => false,
    "keep_alive" => "30m",
    "options" => [
        "num_ctx" => 2048,
        "num_predict" => 135,
        "temperature" => 0.0,
    ],
    "messages" => [
        [
            "role" => "user",
            "content" => $prompt,
            "images" => [$imgB64],
        ],
    ],
]);

$oRes = preMealHttpPost("http://127.0.0.1:11434/api/chat", $ollamaPayload, "application/json", 180);
$ollamaResp = $oRes["body"];
$ollamaErr = $oRes["error"];
$ollamaCode = $oRes["code"];

if ($ollamaResp === false || $ollamaCode !== 200) {
    http_response_code(502);
    $detail = $ollamaErr ?: "Ollama HTTP {$ollamaCode}";
    echo json_encode(["detail" => "Vision service error (Ollama 11434): " . $detail]);
    exit;
}

$decoded = json_decode($ollamaResp, true);
$rawContent = trim((string) ($decoded["message"]["content"] ?? ""));
$rawContent = preg_replace('/^```(?:json)?\s*/i', '', $rawContent);
$rawContent = preg_replace('/\s*```$/i', '', $rawContent);
$parsed = json_decode($rawContent, true);

if (!is_array($parsed)) {
    http_response_code(422);
    echo json_encode(["detail" => "Could not read nutritional data clearly. Try a brighter meal photo."]);
    exit;
}

$isFoodRaw = $parsed["is_food"] ?? true;
$isFood = true;
if (is_bool($isFoodRaw)) {
    $isFood = $isFoodRaw;
} elseif (is_string($isFoodRaw)) {
    $isFood = !in_array(strtolower(trim($isFoodRaw)), ["false", "0", "no"], true);
}

$foodItems = trim((string) ($parsed["food_items"] ?? ""));
$calories = parsePreMealFloat($parsed["calories"] ?? 0);
$carbsG = parsePreMealFloat($parsed["carbs_g"] ?? 0);
$proteinG = parsePreMealFloat($parsed["protein_g"] ?? 0);
$fatG = parsePreMealFloat($parsed["fat_g"] ?? 0);

if (!$isFood
    || strtolower($foodItems) === "not found"
    || strtolower($foodItems) === "none"
    || $foodItems === ""
    || ($calories <= 0 && $carbsG <= 0 && $proteinG <= 0 && $fatG <= 0)) {
    http_response_code(422);
    echo json_encode([
        "detail" => "No edible food detected. Please scan an actual meal, snack, or drink — not a person or object."
    ]);
    exit;
}

$calibrated = calibrateVisionMacros($parsed);
$calibrated = attachInlineRfSimulation($calibrated, $userId);

http_response_code(200);
echo json_encode($calibrated, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
