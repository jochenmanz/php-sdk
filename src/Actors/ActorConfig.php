<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Helpers\IntervalHelper;
use DateInterval;
use InvalidArgumentException;
use JetBrains\PhpStorm\ArrayShape;

class ActorConfig implements \JsonSerializable
{
    /** @var array<string, array<string, string>> className → [paramName → stateClass] */
    private array $stateTypesCache = [];

    /**
     * @param array<string, class-string> $actors daprType → className
     */
    // @mago-expect lint:excessive-parameter-list — actor configuration VO
    public function __construct(
        private array $actors = [],
        private DateInterval|null $idleTimeout = null,
        private DateInterval|null $scanInterval = null,
        private DateInterval|null $drainTimeout = null,
        private bool|null $drainEnabled = null,
        private ReentrantConfig|null $reentrantConfig = null,
        private int|null $remindersStoragePartitions = null,
        private string $cacheClass = FileCache::class,
    ) {
        $this->validate();
    }

    private function validate(): void
    {
        foreach ($this->actors as $daprType => $class) {
            if (!is_string($class)) {
                throw new InvalidArgumentException(
                    "Actor class must be a string, got " . get_debug_type($class) . " for key '{$daprType}'",
                );
            }
            if (!class_exists($class) && !interface_exists($class)) {
                throw new InvalidArgumentException("Actor class '{$class}' does not exist");
            }

            if (class_exists($class)) {
                $this->cacheStateTypes($class);
            }
        }

        if (!class_exists($this->cacheClass)) {
            throw new InvalidArgumentException("Cache class '{$this->cacheClass}' does not exist");
        }

        if ($this->remindersStoragePartitions !== null && $this->remindersStoragePartitions < 1) {
            throw new InvalidArgumentException(
                "Reminders storage partitions must be >= 1, got {$this->remindersStoragePartitions}",
            );
        }
    }

    private function cacheStateTypes(string $className): void
    {
        $reflection = new \ReflectionClass($className);
        if (!$reflection->isInstantiable()) {
            return;
        }

        if (!$reflection->hasMethod('__construct')) {
            return;
        }

        $constructor = $reflection->getMethod('__construct');
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof \ReflectionNamedType) {
                continue;
            }

            $typeName = $type->getName();
            if (!class_exists($typeName)) {
                continue;
            }

            $reflectedType = new \ReflectionClass($typeName);
            if ($reflectedType->isSubclassOf(ActorState::class)) {
                $this->stateTypesCache[$className][$parameter->name] = $typeName;
            }
        }
    }

    /**
     * @return array<string, string> paramName → stateClass
     */
    public function getStateTypes(string $className): array
    {
        return $this->stateTypesCache[$className] ?? [];
    }

    public function getActorClass(string $daprType): string|null
    {
        return $this->actors[$daprType] ?? null;
    }

    /**
     * @return string[] dapr type names
     */
    // @infection-ignore-all — called only internally by jsonSerialize; visibility change is harmless
    public function getSupportedActors(): array
    {
        return array_keys($this->actors);
    }

    public function getIdleTimeout(): DateInterval|null
    {
        return $this->idleTimeout;
    }

    public function getScanInterval(): DateInterval|null
    {
        return $this->scanInterval;
    }

    public function getDrainTimeout(): DateInterval|null
    {
        return $this->drainTimeout;
    }

    public function drainEnabled(): bool|null
    {
        return $this->drainEnabled;
    }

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
