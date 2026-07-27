<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Attributes\DaprType;
use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Helpers\IntervalHelper;
use DateInterval;
use InvalidArgumentException;
use JetBrains\PhpStorm\ArrayShape;
use LogicException;
use ReflectionClass;
use ReflectionException;

class ActorConfig implements \JsonSerializable
{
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
        foreach ($this->actors as $key => $class) {
            if (!is_string($class)) {
                throw new InvalidArgumentException(
                    'Actor class must be a string, got ' . get_debug_type($class) . " for key '{$key}'",
                );
            }
            if (!class_exists($class) && !interface_exists($class)) {
                throw new InvalidArgumentException("Actor class '{$class}' does not exist");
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

    public function getActorTypeFromDaprType(string $daprType): string|null
    {
        if ($this->actors[$daprType] ?? false) {
            return $this->actors[$daprType];
        }

        $map = array_combine($this->getSupportedActors(), $this->actors);

        return $map[$daprType] ?? null;
    }

    /**
     * @return array<string> An array of dapr type names
     * @throws ReflectionException|LogicException
     * @codeCoverageIgnore
     */
    public function getSupportedActors(): array
    {
        return array_map(
            fn(string $type): string => (new ReflectionClass($type)->getAttributes(DaprType::class)
            ?: throw new LogicException("{$type} is missing DaprType attribute"))[0]->newInstance()->type,
            $this->actors,
        );
    }

    public function getIdleTimeout(): DateInterval|null
    {
        return $this->idleTimeout ?? null;
    }

    public function getScanInterval(): DateInterval|null
    {
        return $this->scanInterval ?? null;
    }

    public function getDrainTimeout(): DateInterval|null
    {
        return $this->drainTimeout ?? null;
    }

    public function drainEnabled(): bool|null
    {
        return $this->drainEnabled ?? null;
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
