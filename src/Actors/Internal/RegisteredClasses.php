<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Exceptions\TaskCancelled;
use ReflectionClass;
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
        private readonly RuntimeLog $log,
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
        try {
            return $this->lookUp($reference->actorType);
        } catch (NotFound|TaskCancelled $passThrough) {
            throw $passThrough;
        } catch (\Throwable $exception) {
            // A host override of ActorConfig may fail during lookup; report the actor as not found.
            throw $this->log->notLocated($exception, $reference);
        }
    }

    /**
     * @return class-string<Actor>
     *
     * @throws NotFound
     */
    private function lookUp(string $actorType): string
    {
        $class = $this->config->getActorClass($actorType);
        // ActorConfig validates registered classes when built; a host override can supply another class.
        if ($class === null || !class_exists($class)) {
            throw new NotFound("No actor registered for type '{$actorType}'");
        }

        if (!is_subclass_of($class, Actor::class) || !new ReflectionClass($class)->isInstantiable()) {
            throw new NotFound("Actor class '{$class}' is not a valid actor implementation");
        }

        return $class;
    }

    /** @param class-string<Actor> $class */
    public function bind(Actor $actor, string $class): void
    {
        $this->byActor[$actor] = $class;
    }

    /**
     * @param class-string<Actor> $class
     *
     * @throws NotFound when `$actor` was activated under another class than `$class`
     */
    public function assertBound(Actor $actor, string $class): void
    {
        $bound = $this->byActor[$actor];
        if ($bound !== $class && new ReflectionClass($bound)->getName() !== new ReflectionClass($class)->getName()) {
            throw new NotFound('Actor registration changed while the actor was active');
        }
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
