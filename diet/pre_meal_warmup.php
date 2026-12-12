<?php
require_once __DIR__ . '/pre_meal_http.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");

$visionModel = resolveOllamaVisionModel("qwen2.5vl:3b");
if ($visionModel === null) {
    echo json_encode([
        "status" => "model_missing",
        "http_code" => 404,
        "detail" => "Vision model qwen2.5vl:3b not installed. Run: ollama pull qwen2.5vl:3b",
    ]);
    exit;
}

$payload = json_encode([
    "model" => $visionModel,
    "stream" => false,
    "keep_alive" => "30m",
    "messages" => [],
]);

$res = preMealHttpPost("http://127.0.0.1:11434/api/chat", $payload, "application/json", 20);
$ok = ($res["body"] !== false && $res["code"] === 200);

echo json_encode([
    "status" => $ok ? "warmed" : "unavailable",
    "model" => $visionModel,
    "http_code" => $res["code"],
]);
