<?php

declare(strict_types=1);

/*
 * A sidecar in a process of its own. It hands out one activity, event and actor call until the result arrives, and closes
 * every connection that does not answer a ping in time, as Dapr does. Prints its port and then the result.
 */

use Dapr\Concurrency\Concurrent;
use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Tests\Mocks\GrpcListener;
use Dapr\Tests\Mocks\GrpcServer;

require __DIR__ . '/../../vendor/autoload.php';

const PATIENCE = 0.8;

$result = null;
$codec = new Codec();
$isWorking = false;
$listener = new GrpcListener(onMessage: static function (GrpcServer $server, int $stream, string $path, string $message) use ($codec, &$isWorking, &$result): void {
    if (str_ends_with($path, 'GetWorkItems')) {
        $isWorking = true;
        $server->respond($stream, $codec->encode('WorkItem', ['activityRequest' => ['name' => 'Charge', 'taskId' => 1]]));

        return;
    }
    foreach ([
        'SubscribeTopicEvents' => ['event_message' => [
            'id' => 'order-1',
            'source' => 'shop',
            'type' => 'order',
            'spec_version' => '1.0',
            'data_content_type' => 'application/json',
            'data' => '1',
            'topic' => 'orders',
            'pubsub_name' => 'pubsub',
        ]],
        'SubscribeActorEvents' => ['invoke_request' => ['id' => 'call-1', 'actor_type' => 'Till', 'actor_id' => 'a', 'method' => 'charge']],
    ] as $call => $work) {
        if (!str_ends_with($path, "{$call}Alpha1")) {
            continue;
        }
        $answer = $codec->decode("{$call}RequestAlpha1", $message);
        if (array_key_exists('initial_request', $answer)) {
            $send = static fn(array $sent): string => $codec->encode("{$call}ResponseAlpha1", $sent);
            $isWorking = true;
            $server->respond($stream, $send(['initial_response' => []]), $send($work));
        } else {
            $result = json_encode($answer);
        }

        return;
    }
    if (str_ends_with($path, 'CompleteActivityTask')) {
        $result = $codec->decode('ActivityResponse', $message)['result']['value'];
    }
    $server->respond($stream, '');
    $server->end($stream);
}, onFinish: static function (GrpcServer $server, int $stream) use (&$result): void {
    $result === null || $server->end($stream);
});
echo $listener->port, "\n";

Concurrent::all(static function () use ($listener, &$isWorking, &$result): void {
    $pinged = [];
    for ($end = microtime(true) + 20; $result === null && microtime(true) < $end;) {
        // Before that, the worker may still be starting the process that answers the pings.
        foreach ($isWorking ? $listener->connections : [] as $id => $connection) {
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
