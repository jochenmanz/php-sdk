<?php

declare(strict_types=1);

/*
 * A sidecar in a process of its own. It hands out one activity until its result arrives, and closes every connection that does not
 * answer a ping in time, as Dapr does. Prints its port and then the result.
 */

use Dapr\Concurrency\Concurrent;
use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Tests\Mocks\GrpcListener;
use Dapr\Tests\Mocks\GrpcServer;

require __DIR__ . '/../../vendor/autoload.php';

const PATIENCE = 0.8;

$result = null;
$listener = new GrpcListener(onMessage: static function (GrpcServer $server, int $stream, string $path, string $message) use (&$result): void {
    if (str_ends_with($path, 'GetWorkItems')) {
        $server->respond($stream, new Codec()->encode('WorkItem', ['activityRequest' => ['name' => 'Charge', 'taskId' => 1]]));

        return;
    }
    if (str_ends_with($path, 'CompleteActivityTask')) {
        $result = new Codec()->decode('ActivityResponse', $message)['result']['value'];
    }
    $server->respond($stream, '');
    $server->end($stream);
});
echo $listener->port, "\n";

Concurrent::all(static function () use ($listener, &$result): void {
    $pinged = [];
    for ($end = microtime(true) + 6; $result === null && microtime(true) < $end;) {
        foreach ($listener->connections as $id => $connection) {
            $acknowledged = count(array_filter($connection->control, static fn(Frame $frame): bool => $frame->type === Frame::PING));
            [$count, $since] = $pinged[$id] ?? [0, 0.0];
            if ($acknowledged === $count) {
                $pinged[$id] = [$count + 1, microtime(true)];
                $connection->write(Frame::PING, 0, 0, 'are you?');
            } elseif ((microtime(true) - $since) > PATIENCE) {
                $connection->close();
                unset($listener->connections[$id]);
            }
        }
        Concurrent::delay(0.02);
    }
    Concurrent::delay(0.1);
});
echo $result;
