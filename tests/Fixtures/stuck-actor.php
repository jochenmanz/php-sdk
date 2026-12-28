<?php

declare(strict_types=1);

/*
 * Runs a call of an actor that never ends, until the process is killed; see `TurnLockTest`.
 */

use Dapr\Actors\Actor;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Testing\FakeSidecar;
use GuzzleHttp\Psr7\ServerRequest;

require __DIR__ . '/../../vendor/autoload.php';

#[ActorInterface]
interface Stuck
{
    public function hang(): void;
}

final class StuckActor extends Actor implements Stuck
{
    #[\Override]
    public function hang(): void
    {
        echo "running\n";
        sleep(60);
    }
}

new DaprAppBuilder()
    ->daprClient(new FakeSidecar()->client())
    ->actors(['Shared' => StuckActor::class])
    ->build()
    ->handle(new ServerRequest('PUT', '/actors/Shared/stuck/method/hang'));
