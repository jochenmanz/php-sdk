<?php

declare(strict_types=1);

namespace Dapr\Actors\Attributes;

/**
 * Marks an interface as an actor's remote API.
 *
 * Remote callers (other apps through Dapr, ActorProxy, timer callbacks) can invoke only the
 * methods declared on marked interfaces that the registered actor class implements.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ActorInterface {}
