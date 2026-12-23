<?php

declare(strict_types=1);

/*
 * App that hosts an actor for a dispatching actor worker; `ActorWorkerTest` runs it on PHP's built-in web server.
 */

use Dapr\Actors\AbstractActor;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\ServerRequest;

require __DIR__ . '/../../vendor/autoload.php';

#[ActorInterface]
interface WhereActor
{
    public function where(): string;
}

final class WhereActorHost extends AbstractActor implements WhereActor
{
    #[\Override]
    public function getType(): string
    {
        return 'Streamed';
    }

    #[\Override]
    public function where(): string
    {
        return PHP_SAPI . " {$this->id}";
    }
}

$handler = new DaprAppBuilder()->actors(['Streamed' => WhereActorHost::class])->build();
new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
