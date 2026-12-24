<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Internal\NotFound;
use WeakMap;

/**
 * Finds the class registered for an actor type, and remembers under which one each actor was activated.
 *
 * @internal
 */
final class RegisteredClasses
{
    /** @var WeakMap<Actor, class-string<Actor>> */
    private WeakMap $byActor;

    /** @var array<class-string, array<string, string>> declared names by class and lower-cased name */
    private array $remoteMethods = [];

    public function __construct(
        private readonly ActorConfig $config,
    ) {
        $this->byActor = new WeakMap();
    }

    /**
     * @return class-string<Actor>
     *
     * @throws NotFound
     */
    public function find(ActorReference $reference): string
    {
        return (
            $this->config->getActorClass($reference->actorType) ?? throw new NotFound(
                "No actor registered for type '{$reference->actorType}'",
            )
        );
    }

    /** @param class-string<Actor> $class */
    public function bind(Actor $actor, string $class): void
    {
        $this->byActor[$actor] = $class;
    }

    /**
     * @return string the declared name of a remote method, which callers may spell in any case
     *
     * @throws NotFound when the method is not declared on a marked remote interface
     */
    public function methodOf(Actor $actor, string $method): string
    {
        $class = $this->byActor[$actor] ?? $actor::class;

        return $this->remoteMethod($class, $method) ?? throw new NotFound("Actor '{$class}' has no method '{$method}'");
    }

    /**
     * @param class-string $class
     *
     * @return ?string the declared name of the method, or null when it is not declared on a marked remote interface
     */
    public function remoteMethod(string $class, string $method): ?string
    {
        $this->remoteMethods[$class] ??= RemoteApi::forClass($class);

        return $this->remoteMethods[$class][strtolower($method)] ?? null;
    }
}
