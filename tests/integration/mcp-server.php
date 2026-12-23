<?php

declare(strict_types=1);

/*
 * A minimal MCP server with one tool. Usage: php -S 127.0.0.1:9504 mcp-server.php
 */

/** @var array{id?: int|string, method?: string, params?: array<string, mixed>} $call */
$call = json_decode((string) file_get_contents('php://input'), true) ?? [];
$result = match ($call['method'] ?? '') {
    'initialize' => [
        'protocolVersion' => $call['params']['protocolVersion'],
        'capabilities' => ['tools' => new stdClass()],
        'serverInfo' => ['name' => 'weather', 'version' => '1'],
    ],
    'ping' => new stdClass(),
    'tools/list' => ['tools' => [[
        'name' => 'forecast',
        'description' => 'Weather in a city',
        'inputSchema' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
    ]]],
    'tools/call' => ['content' => [['type' => 'text', 'text' => "sunny in {$call['params']['arguments']['city']}"]]],
    default => null,
};
if ($result === null) {
    http_response_code($_SERVER['REQUEST_METHOD'] === 'POST' ? 202 : 405); // a notification, or a request for a stream
    return;
}
header('Content-Type: application/json');
echo json_encode(['jsonrpc' => '2.0', 'id' => $call['id'] ?? null, 'result' => $result], JSON_THROW_ON_ERROR);
