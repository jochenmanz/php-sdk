<?php

declare(strict_types=1);

// A stand-in app for the sidecar's app channel: records every request it receives as one JSON line and answers with
// the status named in the `status` file next to the log (default 200), so a probe can test non-2xx acknowledgements.

// up.sh's readiness probe; not a sidecar call, so it is not recorded
if ($_SERVER['REQUEST_URI'] === '/fixture-ready') {
    http_response_code(204);
    return;
}

$dir = getenv('RECORDER_DIR') ?: sys_get_temp_dir();
$status = is_file("{$dir}/status") ? (int) trim((string) file_get_contents("{$dir}/status")) : 200;
$headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_') || in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
        $headers[strtolower(str_replace('_', '-', preg_replace('/^HTTP_/', '', $name)))] = $value;
    }
}
file_put_contents(
    "{$dir}/requests.jsonl",
    json_encode([
        'at' => microtime(true),
        'method' => $_SERVER['REQUEST_METHOD'],
        'uri' => $_SERVER['REQUEST_URI'],
        'headers' => $headers,
        'body' => file_get_contents('php://input'),
        'answered' => $status,
    ], JSON_UNESCAPED_SLASHES)
        . "\n",
    FILE_APPEND | LOCK_EX,
);

http_response_code($status);
header('Content-Type: application/json');
echo '{}';
