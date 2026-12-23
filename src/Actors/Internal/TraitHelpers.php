<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorTrait;
use Dapr\Client\Handlers\ActorHandler;
use ReflectionMethod;

/**
 * Prepares the timer and reminder helpers of an actor that uses {@see ActorTrait}.
 *
 * @internal
 */
final class TraitHelpers
{
    private function __construct() {}

    /**
     * Binds `$handler` unless the object factory called `init()` already, and always addresses `$reference`.
     *
     * Only the trait's own `init()` is invoked; actors overriding `init()` manage their own helper wiring.
     */
    public static function init(Actor $actor, ?ActorHandler $handler, ActorReference $reference): void
    {
        $init = self::traitInit($actor);
        // The trait's properties belong to the class that uses it, which declares the method.
        $class = $init?->getDeclaringClass();
        if ($init === null || $class === null) {
            return;
        }

        if (!$class->getProperty('actorHandler')->isInitialized($actor)) {
            if ($handler === null) {
                return;
            }

            $init->invoke($actor, $handler, $reference);
        }
        $class->getProperty('reference')->setValue($actor, $reference);
    }

    /** The {@see ActorTrait} `init()` of `$actor`, or null when it has none or declares its own. */
    private static function traitInit(Actor $actor): ?ReflectionMethod
    {
        if (!method_exists($actor, 'init')) {
            return null;
        }

        $init = new ReflectionMethod($actor, 'init');
        $traitInit = new ReflectionMethod(ActorTrait::class, 'init');

        return $init->getFileName() === $traitInit->getFileName()
        && $init->getStartLine() === $traitInit->getStartLine()
            ? $init
            : null;
    }
}
