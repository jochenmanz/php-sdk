<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Client\Handlers\ActorHandler;
use ReflectionProperty;

/**
 * Connects an actor that the object factory has created to its sidecar.
 *
 * @internal
 */
final class ActorBinding
{
    private function __construct() {}

    /**
     * Always addresses `$reference`. Timers and reminders use `$handler` unless the object factory called `init()` already.
     * The states are new also when the factory returns an actor that was used before.
     */
    public static function bind(Actor $actor, ActorHandler $handler, ActorReference $reference): ActorStates
    {
        if (new ReflectionProperty(Actor::class, 'actorHandler')->isInitialized($actor)) {
            new ReflectionProperty(Actor::class, 'reference')->setValue($actor, $reference);
        } else {
            $actor->init($handler, $reference);
        }
        $states = new ActorStates($handler, $reference);
        new ReflectionProperty(Actor::class, 'states')->setValue($actor, $states);

        return $states;
    }
}
