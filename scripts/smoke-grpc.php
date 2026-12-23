<?php

declare(strict_types=1);

use Dapr\Concurrency\Concurrent;
use Dapr\Grpc\Internal\Channel;
use Dapr\Mocks\GrpcServer;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../tests/Mocks/GrpcServer.php';

// Exercise a complete RPC with only the runtime dependencies installed.
$server = new GrpcServer(static function (GrpcServer $server, int $stream): void {
    $server->respond($stream, '');
    $server->end($stream);
});
Concurrent::all(static fn() => new Channel($server->client)->unary('/TaskHubSidecarService/Hello', [], 1.0));
