<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Attributes\DaprType;
use Dapr\Helpers\IntervalHelper;
use DateInterval;
use JetBrains\PhpStorm\ArrayShape;
use LogicException;
use ReflectionClass;
use ReflectionException;

class ActorConfig implements \JsonSerializable
{
    // @mago-expect lint:excessive-parameter-list — actor configuration VO
    public function __construct(
        private array $actorNameToType = [],
        private DateInterval|null $idleTimeout = null,
        private DateInterval|null $scanInterval = null,
        private DateInterval|null $drainTimeout = null,
        private bool|null $drainEnabled = null,
        private ReentrantConfig|null $reentrantConfig = null,
        private int|null $remindersStoragePartitions = null,
    ) {}

    public function getActorTypeFromDaprType(string $daprType): string|null
    {
        if ($this->actorNameToType[$daprType] ?? false) {
            return $this->actorNameToType[$daprType];
        }

        $actors = array_combine($this->getSupportedActors(), $this->actorNameToType);

        return $actors[$daprType] ?? null;
    }

    /**
     * @return array An array of dapr types
     * @throws ReflectionException | LogicException
     * @codeCoverageIgnore
     */
    public function getSupportedActors(): array
    {
        $actors = array_map(
            fn(string $type): string => (new ReflectionClass($type)->getAttributes(DaprType::class)
            ?: throw new LogicException("{$type} is missing DaprType attribute"))[0]->newInstance()->type,
            $this->actorNameToType,
        );

        return $actors;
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
