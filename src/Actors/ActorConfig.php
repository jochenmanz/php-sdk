<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Cache\FileCache;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\Internal\RemoteApi;
use Dapr\Helpers\Internal\IntervalHelper;
use DateInterval;
use InvalidArgumentException;
use JetBrains\PhpStorm\ArrayShape;

// @mago-expect lint:cyclomatic-complexity,kan-defect — configuration fields map independently to optional Dapr JSON keys; registration checks run in order
class ActorConfig implements \JsonSerializable
{
    /** @var array<string, array<string, class-string<ActorState>>> */
    private array $stateTypesCache = [];
    /** @var array<string, array<string, string>> */
    private array $remoteMethods = [];
    /** @var array<array-key, string> */
    private array $actors;
    /** @var class-string */
    private string $cacheClass;

    /**
     * @param array<array-key, mixed> $actors
     * @param bool $keepActive retains activated actors in memory between turns to avoid reloading state. Enable only
     *                         when a single long-running PHP process serves the app; multiple processes would hold
     *                         divergent copies and overwrite one another's changes.
     */
    // @mago-expect lint:excessive-parameter-list — actor configuration VO
    public function __construct(
        array $actors = [],
        private ?DateInterval $idleTimeout = null,
        private ?DateInterval $scanInterval = null,
        private ?DateInterval $drainTimeout = null,
        private ?bool $drainEnabled = null,
        private ?ReentrantConfig $reentrantConfig = null,
        private ?int $remindersStoragePartitions = null,
        string $cacheClass = MemoryCache::class,
        private bool $keepActive = false,
    ) {
        $this->actors = $this->validate($actors, $cacheClass);
    }

    /**
     * @throws InvalidArgumentException
     * @psalm-assert class-string<Actor> $class
     */
    private static function assertActorClass(string $class): void
    {
        if (interface_exists($class)) {
            throw new InvalidArgumentException(
                "Actor class '{$class}' is an interface; register the class that implements it",
            );
        }
        if (!class_exists($class)) {
            throw new InvalidArgumentException("Actor class '{$class}' does not exist");
        }
        if (!is_subclass_of($class, Actor::class)) {
            throw new InvalidArgumentException("Actor class '{$class}' must implement " . Actor::class);
        }
        if (!new \ReflectionClass($class)->isInstantiable()) {
            throw new InvalidArgumentException(
                "Actor class '{$class}' cannot be instantiated; register a concrete class",
            );
        }
    }

    /**
     * @param array<array-key, mixed> $actors
     * @return array<array-key, string>
     */
    private function validate(array $actors, string $cacheClass): array
    {
        $validatedActors = [];
        // @mago-expect analysis:mixed-assignment — actor values arrive untyped and are validated before use
        foreach ($actors as $daprType => $class) {
            if (!is_string($daprType) || $daprType === '') {
                throw new InvalidArgumentException(
                    "Actor types are the keys of the map (['Counter' => Counter::class]), got key '{$daprType}' (an unnamed or purely numeric key)",
                );
            }
            if (!is_string($class)) {
                throw new InvalidArgumentException(
                    'Actor class must be a string, got ' . get_debug_type($class) . " for key '{$daprType}'",
                );
            }
            self::assertActorClass($class);

            $this->cacheStateTypes($class);

            $this->remoteMethods[$class] ??= RemoteApi::forClass($class);
            $validatedActors[$daprType] = $class;
        }

        if (!class_exists($cacheClass)) {
            throw new InvalidArgumentException("Cache class '{$cacheClass}' does not exist");
        }
        if ($this->reentrantConfig !== null && is_a($cacheClass, FileCache::class, true)) {
            // A reentrant call in another process may commit first, and the outer turn would then overwrite the
            // shared cache file with the stale value it read earlier.
            throw new InvalidArgumentException('Reentrant actors cannot use ' . FileCache::class . '; use MemoryCache');
        }
        $this->cacheClass = $cacheClass;

        if ($this->remindersStoragePartitions !== null && $this->remindersStoragePartitions < 1) {
            throw new InvalidArgumentException(
                "Reminders storage partitions must be >= 1, got {$this->remindersStoragePartitions}",
            );
        }

        return $validatedActors;
    }

    /** @param class-string $className */
    private function cacheStateTypes(string $className): void
    {
        if (array_key_exists($className, $this->stateTypesCache)) {
            return;
        }
        $reflection = new \ReflectionClass($className);
        if (!$reflection->isInstantiable()) {
            return;
        }

        if (!$reflection->hasMethod('__construct')) {
            return;
        }

        $constructor = $reflection->getMethod('__construct');
        $stateTypes = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof \ReflectionNamedType) {
                continue;
            }

            $typeName = $type->getName();
            if (!class_exists($typeName)) {
                continue;
            }

            if (is_subclass_of($typeName, ActorState::class)) {
                if (in_array($typeName, $stateTypes, true)) {
                    throw new InvalidArgumentException(
                        "Actor '{$className}' injects state type '{$typeName}' more than once; use distinct state classes",
                    );
                }
                $stateTypes[$parameter->name] = $typeName;
            }
        }
        $this->stateTypesCache[$className] = $stateTypes;
    }

    /**
     * @return array<string, class-string<ActorState>> paramName → stateClass
     */
    public function getStateTypes(string $className): array
    {
        return $this->stateTypesCache[$className] ?? [];
    }

    /**
     * @internal
     * @param class-string $class
     */
    final public function remoteMethod(string $class, string $method): ?string
    {
        $this->remoteMethods[$class] ??= RemoteApi::forClass($class);

        return $this->remoteMethods[$class][strtolower($method)] ?? null;
    }

    public function getActorClass(string $daprType): ?string
    {
        return $this->actors[$daprType] ?? null;
    }

    /**
     * @return list<array-key> dapr type names
     */
    public function getSupportedActors(): array
    {
        return array_keys($this->actors);
    }

    public function getIdleTimeout(): ?DateInterval
    {
        return $this->idleTimeout;
    }

    public function getScanInterval(): ?DateInterval
    {
        return $this->scanInterval;
    }

    public function getDrainTimeout(): ?DateInterval
    {
        return $this->drainTimeout;
    }

    public function keepsActive(): bool
    {
        return $this->keepActive;
    }

    public function drainEnabled(): ?bool
    {
        return $this->drainEnabled;
    }

    /**
     * @return class-string
     */
    public function getCacheClass(): string
    {
        return $this->cacheClass;
    }

    #[\Override]
    #[ArrayShape([
        'entities' => '',
        'drainRebalancedActors' => '',
        'drainOngoingCallTimeout' => 'mixed',
        'actorScanInterval' => 'mixed',
        'actorIdleTimeout' => 'mixed',
    ])]
    public function jsonSerialize(): array
    {
        return array_merge(
            [
                'entities' => $this->getSupportedActors(),
            ],
            $this->idleTimeout ? ['actorIdleTimeout' => IntervalHelper::normalizeInterval($this->idleTimeout)] : [],
            $this->scanInterval ? ['actorScanInterval' => IntervalHelper::normalizeInterval($this->scanInterval)] : [],
            $this->drainTimeout
                ? [
                    'drainOngoingCallTimeout' => IntervalHelper::normalizeInterval($this->drainTimeout),
                ] : [],
            $this->drainEnabled !== null ? ['drainRebalancedActors' => $this->drainEnabled] : [],
            $this->reentrantConfig
                ? [
                    'reentrancy' => array_merge(
                        ['enabled' => true],
                        $this->reentrantConfig->maxStackDepth
                            ? ['maxStackDepth' => $this->reentrantConfig->maxStackDepth]
                            : [],
                    ),
                ] : [],
            $this->remindersStoragePartitions === null
                ? []
                : ['remindersStoragePartitions' => $this->remindersStoragePartitions],
        );
    }
}
