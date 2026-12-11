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
        if ($maxDim > 768 && $origW > 0 && $origH > 0) {
            $scale = 768.0 / $maxDim;
            $newW = max(1, (int) round($origW * $scale));
            $newH = max(1, (int) round($origH * $scale));
            $dstImg = imagecreatetruecolor($newW, $newH);
            imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            ob_start();
            imagejpeg($dstImg, null, 82);
            $rawImgBytes = ob_get_clean();
            imagedestroy($dstImg);
        }
        imagedestroy($srcImg);
    }
}
$imgB64 = base64_encode($rawImgBytes);
$prompt = "Analyze this pre-meal food plate image for a diabetic patient. Return ONLY valid JSON with these exact keys: food_items (string), calories (float), carbs_g (float), fiber_g (float), net_carbs_g (float), protein_g (float), fat_g (float), gi_tier (int: 1=Low GI, 2=Medium GI, 3=High GI), desi_plate_swap (concise practical Indian meal swap suggestion).";

$ollamaPayload = json_encode([
    "model" => "qwen2.5vl:3b",
    "stream" => false,
    "format" => "json",
    "options" => [
        "num_ctx" => 8192,
        "temperature" => 0.1,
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

$carbs = (float) ($parsed["carbs_g"] ?? 35.0);
$fiber = (float) ($parsed["fiber_g"] ?? 4.0);
$netCarbs = (float) ($parsed["net_carbs_g"] ?? max(0.0, $carbs - $fiber));
$gi = max(1, min(3, (int) ($parsed["gi_tier"] ?? 2)));

echo json_encode([
    "food_items" => (string) ($parsed["food_items"] ?? "Scanned Meal"),
    "calories" => (float) ($parsed["calories"] ?? 380.0),
    "carbs_g" => $carbs,
    "fiber_g" => $fiber,
    "net_carbs_g" => $netCarbs,
    "protein_g" => (float) ($parsed["protein_g"] ?? 12.0),
    "fat_g" => (float) ($parsed["fat_g"] ?? 10.0),
    "gi_tier" => $gi,
    "desi_plate_swap" => (string) ($parsed["desi_plate_swap"] ?? "Reduce refined carbs by 25% and pair with curd or keerai poriyal."),
]);
