<?php
/**
 * Shared HTTP POST helper with native PHP stream fallback when XAMPP Apache lacks php_curl.dll.
 *
 * @return array{code:int, body:string|false, error:string}
 */
function preMealHttpPost(string $url, string $body, string $contentType = "application/json", int $timeoutSec = 60): array {
    if (function_exists("curl_init")) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ["Content-Type: " . $contentType],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeoutSec),
            CURLOPT_TIMEOUT => $timeoutSec,
        ]);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ["code" => $code, "body" => $resp, "error" => $err];
    }

    $ctx = stream_context_create([
        "http" => [
            "method" => "POST",
            "header" => "Content-Type: {$contentType}\r\nConnection: close\r\n",
            "content" => $body,
            "timeout" => (float) $timeoutSec,
            "ignore_errors" => true,
        ],
    ]);

    $err = "";
    set_error_handler(function ($severity, $message) use (&$err) {
        $err = $message;
        return true;
    });
    $resp = file_get_contents($url, false, $ctx);
    restore_error_handler();

    $code = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $hdr) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $hdr, $m)) {
                $code = (int) $m[1];
                break;
            }
        }
    }

    return ["code" => $code, "body" => $resp, "error" => $err];
}

/**
 * Resolves an available Ollama vision model (preferring qwen2.5vl:3b).
 */
function resolveOllamaVisionModel(string $preferred = "qwen2.5vl:3b"): ?string {
    $ctx = stream_context_create([
        "http" => ["method" => "GET", "timeout" => 1.5, "ignore_errors" => true],
    ]);
    $raw = @file_get_contents("http://127.0.0.1:11434/api/tags", false, $ctx);
    if ($raw === false) {
        return $preferred;
    }
    $data = json_decode($raw, true);
    $models = $data["models"] ?? null;
    if (!is_array($models)) {
        return $preferred;
    }

    $candidates = ["qwen2.5vl:3b", "qwen2.5vl", "qwen3-vl", "llama3.2-vision", "minicpm-v", "moondream", "llava"];
    $installed = [];
    foreach ($models as $m) {
        $name = (string) ($m["name"] ?? $m["model"] ?? "");
        if ($name !== "") {
            $installed[] = $name;
        }
    }

    if (in_array($preferred, $installed, true)) {
        return $preferred;
    }
    foreach ($candidates as $prefix) {
        foreach ($installed as $name) {
            if (stripos($name, $prefix) === 0) {
                return $name;
            }
        }
    }
    return null;
}
