<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Client\Handlers\ActorHandler;
use ReflectionProperty;

/**
 * Prepares the timers and reminders of an actor that the object factory has created.
 *
 * @internal
 */
final class ActorBinding
{
    private function __construct() {}

    /**
     * Binds `$handler` unless the object factory called `init()` already, and always addresses `$reference`.
     */
    public static function bind(Actor $actor, ?ActorHandler $handler, ActorReference $reference): void
    {
        if (new ReflectionProperty(Actor::class, 'actorHandler')->isInitialized($actor)) {
            new ReflectionProperty(Actor::class, 'reference')->setValue($actor, $reference);
        } elseif ($handler !== null) {
            $actor->init($handler, $reference);
        }
    }
}
