<?php

declare(strict_types=1);

/*
 * An app process that calls an actor of its own; see `TurnLockTest`. Usage: php locked-actor.php <method> [seconds]
 *
 * It repeats the call for so many seconds, and prints the status of each answer.
 */

use Dapr\Actors\Actor;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\SidecarConfig;
use GuzzleHttp\Psr7\ServerRequest;

require __DIR__ . '/../../vendor/autoload.php';

#[ActorInterface]
interface Locked
{
    public function hang(): void;

    public function meet(): void;
}

final class LockedActor extends Actor implements Locked
{
    #[\Override]
    public function hang(): void
    {
        echo "running\n";
        sleep(60);
    }

    /** Nobody else may be here at the same time. */
    #[\Override]
    public function meet(): void
    {
        $sign = sys_get_temp_dir() . '/occupied';
        if (!@fopen($sign, 'x')) {
            echo "overlap\n";

            return;
        }
        usleep(random_int(0, 100));
        unlink($sign);
    }
}

$app = new DaprAppBuilder()
    ->daprClient(DaprClient::create(new SidecarConfig('http://127.0.0.1:9')))
    ->actors(['Shared' => LockedActor::class])
    ->build();
$end = microtime(true) + (float) ($argv[2] ?? 0);
do {
    echo $app->handle(new ServerRequest('PUT', "/actors/Shared/a/method/{$argv[1]}"))->getStatusCode(), "\n";
} while (microtime(true) < $end);
