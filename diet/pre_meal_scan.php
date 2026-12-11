<?php
set_time_limit(120);
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["detail" => "Method not allowed. Use POST."]);
    exit;
}

if (!isset($_FILES["image"]) || $_FILES["image"]["error"] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(["detail" => "Missing or invalid image upload."]);
    exit;
}

$tmpPath = $_FILES["image"]["tmp_name"];
$mime = $_FILES["image"]["type"] ?: "image/jpeg";
$name = $_FILES["image"]["name"] ?: "plate.jpg";

// 1. Try FastAPI vision service (port 8000)
$ch = curl_init("http://127.0.0.1:8000/api/vision/pre-meal-scan");
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => [
        "image" => new CURLFile($tmpPath, $mime, $name),
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 2,
    CURLOPT_TIMEOUT => 60,
]);
$response = curl_exec($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($response !== false && $httpCode >= 200 && $httpCode < 300) {
    http_response_code($httpCode);
    echo $response;
    exit;
}

// 2. Fallback: downscale image to max 768px & call local Ollama qwen2.5vl:3b directly (port 11434)
$rawImgBytes = file_get_contents($tmpPath);
if (function_exists("imagecreatefromstring") && function_exists("imagejpeg")) {
    $srcImg = @imagecreatefromstring($rawImgBytes);
    if ($srcImg !== false) {
        $origW = imagesx($srcImg);
        $origH = imagesy($srcImg);
        $maxDim = max($origW, $origH);
        if ($maxDim > 448 && $origW > 0 && $origH > 0) {
            $scale = 448.0 / $maxDim;
            $newW = max(1, (int) round($origW * $scale));
            $newH = max(1, (int) round($origH * $scale));
            $dstImg = imagecreatetruecolor($newW, $newH);
            imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            ob_start();
            imagejpeg($dstImg, null, 72);
            $rawImgBytes = ob_get_clean();
            imagedestroy($dstImg);
        }
        imagedestroy($srcImg);
    }
}
$imgB64 = base64_encode($rawImgBytes);
$prompt = "Check if this image clearly shows edible human food or a beverage. If it shows a person/selfie, animal, object, screen, document, empty plate, or non-food, set is_food to false, food_items to 'Not Found', and all numeric fields to 0. Keep desi_plate_swap under 12 words. Return ONLY strict JSON with keys: is_food, food_items, calories, carbs_g, fiber_g, net_carbs_g, protein_g, fat_g, gi_tier (1|2|3), desi_plate_swap.";

$ollamaPayload = json_encode([
    "model" => "qwen2.5vl:3b",
    "stream" => false,
    "format" => "json",
    "keep_alive" => "30m",
    "options" => [
        "num_ctx" => 2048,
        "num_predict" => 160,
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

$ch2 = curl_init("http://127.0.0.1:11434/api/chat");
curl_setopt_array($ch2, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $ollamaPayload,
    CURLOPT_HTTPHEADER => ["Content-Type: application/json"],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 90,
]);
$ollamaResp = curl_exec($ch2);
$ollamaCode = (int) curl_getinfo($ch2, CURLINFO_HTTP_CODE);
$ollamaErr = curl_error($ch2);
curl_close($ch2);

if ($ollamaResp === false || $ollamaCode < 200 || $ollamaCode >= 300) {
    http_response_code(502);
    $detail = $ollamaErr ?: ("HTTP {$ollamaCode}: " . substr((string) $ollamaResp, 0, 180));
    echo json_encode(["detail" => "Vision service error (Ollama 11434): " . $detail]);
    exit;
}

$decoded = json_decode($ollamaResp, true);
$rawContent = trim((string) ($decoded["message"]["content"] ?? ""));
$rawContent = preg_replace('/^```(?:json)?\s*/i', '', $rawContent);
$rawContent = preg_replace('/\s*```$/', '', $rawContent);
$parsed = json_decode($rawContent, true);

if (!is_array($parsed)) {
    http_response_code(502);
    echo json_encode(["detail" => "Failed to parse Ollama vision JSON."]);
    exit;
}

$isFoodRaw = $parsed["is_food"] ?? false;
$isFood = ($isFoodRaw === true || strtolower(trim((string) $isFoodRaw)) === "true");
$foodItems = trim((string) ($parsed["food_items"] ?? ""));
$invalidNames = ["", "not found", "unspecified", "unknown", "none", "no food", "n/a"];

$calories = (float) ($parsed["calories"] ?? 0.0);
$carbs = (float) ($parsed["carbs_g"] ?? 0.0);
$fiber = (float) ($parsed["fiber_g"] ?? 0.0);
$protein = (float) ($parsed["protein_g"] ?? 0.0);
$fat = (float) ($parsed["fat_g"] ?? 0.0);

if (
    !$isFood ||
    in_array(strtolower($foodItems), $invalidNames, true) ||
    ($carbs <= 0.0 && $protein <= 0.0 && $fat <= 0.0 && $calories <= 0.0)
) {
    http_response_code(422);
    echo json_encode([
        "detail" => "Food Not Found (Unspecified Item). Please capture or upload a clear photo of a meal or drink.",
    ]);
    exit;
}

$netCarbs = (float) ($parsed["net_carbs_g"] ?? max(0.0, $carbs - $fiber));
$gi = max(1, min(3, (int) ($parsed["gi_tier"] ?? 2)));

echo json_encode([
    "is_food" => true,
    "food_items" => $foodItems,
    "calories" => $calories,
    "carbs_g" => $carbs,
    "fiber_g" => $fiber,
    "net_carbs_g" => $netCarbs,
    "protein_g" => $protein,
    "fat_g" => $fat,
    "gi_tier" => $gi,
    "desi_plate_swap" => (string) ($parsed["desi_plate_swap"] ?? "Reduce refined carbs and pair with curd or keerai."),
]);
