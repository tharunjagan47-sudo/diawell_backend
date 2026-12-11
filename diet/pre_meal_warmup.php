<?php
header("Content-Type: application/json; charset=UTF-8");

$ch = curl_init("http://127.0.0.1:11434/api/generate");
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode([
        "model" => "qwen2.5vl:3b",
        "prompt" => "",
        "keep_alive" => "30m",
    ]),
    CURLOPT_HTTPHEADER => ["Content-Type: application/json"],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 1,
    CURLOPT_TIMEOUT => 3,
]);
@curl_exec($ch);
@curl_close($ch);
echo json_encode(["status" => "warmed"]);
