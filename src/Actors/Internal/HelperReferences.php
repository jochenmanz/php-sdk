<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use WeakMap;

/**
 * The scope that the {@see \Dapr\Actors\ActorTrait} helpers of an actor instance take their reference from, for each
 * instance whose helpers a hosted runtime set up.
 *
 * Keyed by the instance itself and held weakly, so a scope ends with its instance and never follows a clone: a clone
 * that an object factory makes of a set-up instance starts without one, and the runtime that sets it up gives it its
 * own. Nothing is stored on the actor, so a class that uses the trait keeps every property name to itself.
 *
 * @internal
 */
final class HelperReferences
{
    /** @var WeakMap<object, ReferenceScope>|null */
    private static ?WeakMap $scopes = null;

    /** The scope of `$actor`, made on first use. An instance that serves several activations keeps one scope. */
    public static function scopeOf(object $actor): ReferenceScope
    {
        self::$scopes ??= new WeakMap();

        return self::$scopes[$actor] ??= new ReferenceScope();
    }

    /** The reference that the helpers of `$actor` address now, or null when none is scoped for the code running now. */
    public static function current(object $actor): ?ActorReference
    {
        return (self::$scopes[$actor] ?? null)?->current();
    }
}
