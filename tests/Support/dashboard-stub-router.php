<?php

declare(strict_types=1);

$directory = (string) getenv('WATCHKEEPER_STUB_DIRECTORY');
$response = json_decode((string) file_get_contents("{$directory}/response.json"), true, 512, JSON_THROW_ON_ERROR);
$response = is_array($response) ? $response : [];

file_put_contents("{$directory}/requests.jsonl", json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'uri' => $_SERVER['REQUEST_URI'] ?? '',
    'headers' => getallheaders(),
    'body' => (string) file_get_contents('php://input'),
], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);

$delay = $response['delay'] ?? 0;
sleep(is_int($delay) ? $delay : 0);

$status = $response['status'] ?? 500;
http_response_code(is_int($status) ? $status : 500);

foreach (is_array($response['headers'] ?? null) ? $response['headers'] : [] as $name => $value) {
    if (is_string($name) && is_string($value)) {
        header("{$name}: {$value}");
    }
}

$body = $response['body'] ?? '';
$repeat = $response['repeat'] ?? 1;
echo str_repeat(is_string($body) ? $body : '', is_int($repeat) ? $repeat : 1);
