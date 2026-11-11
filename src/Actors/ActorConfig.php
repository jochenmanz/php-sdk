<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Helpers\IntervalHelper;
use DateInterval;
use InvalidArgumentException;
use JetBrains\PhpStorm\ArrayShape;

// @mago-expect lint:cyclomatic-complexity — configuration fields map independently to optional Dapr JSON keys
class ActorConfig implements \JsonSerializable
{
    /** @var array<string, array<string, class-string<ActorState>>> className → [paramName → stateClass] */
    private array $stateTypesCache = [];
    /** @var array<array-key, string> daprType → className */
    private array $actors;

    /**
     * @param array<array-key, mixed> $actors daprType → className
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
        private string $cacheClass = FileCache::class,
    ) {
        $this->actors = $this->validate($actors);
    }

    /**
     * @param array<array-key, mixed> $actors
     * @return array<array-key, string>
     */
    private function validate(array $actors): array
    {
        $validatedActors = [];
        // @mago-expect analysis:mixed-assignment — actor values arrive untyped and are validated before use
        foreach ($actors as $daprType => $class) {
            if (!is_string($class)) {
                throw new InvalidArgumentException(
                    'Actor class must be a string, got ' . get_debug_type($class) . " for key '{$daprType}'",
                );
            }
            if (!class_exists($class) && !interface_exists($class)) {
                throw new InvalidArgumentException("Actor class '{$class}' does not exist");
            }

            if (class_exists($class)) {
                $this->cacheStateTypes($class);
            }

            $validatedActors[$daprType] = $class;
        }

        if (!class_exists($this->cacheClass)) {
            throw new InvalidArgumentException("Cache class '{$this->cacheClass}' does not exist");
        }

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

    public function getActorClass(string $daprType): ?string
    {
        return $this->actors[$daprType] ?? null;
    }

    /**
     * @return list<array-key> dapr type names
     */
    // @infection-ignore-all — called only internally by jsonSerialize; visibility change is harmless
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
