<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Attributes\DaprType;
use Dapr\Formats;
use Dapr\Serialization\ISerializer;
use Dapr\Serialization\Serializers\ISerialize;
use DateInterval;
use JetBrains\PhpStorm\ArrayShape;
use LogicException;
use ReflectionClass;
use ReflectionException;

/**
 * Class ActorConfig
 *
 * Handles configuration which is called on /dapr/config
 *
 * @package Dapr\Actors
 */
class ActorConfig implements ISerialize
{
    /**
     * ActorConfig constructor.
     *
     * @param array $actorNameToType An array of dapr types to concrete types
     * @param DateInterval|null $idleTimeout How long an actor may be idle before being deactivated
     * @param DateInterval|null $scanInterval How often to scan for actors to deactivate
     * @param DateInterval|null $drainTimeout How long to wait when draining, before ending the actor
     * @param bool|null $drainEnabled Whether draining actors is enabled
     */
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

    /**
     * Given a Dapr Type, returns the name of a concrete implementation
     *
     * @param string $dapr_type The dapr type
     *
     * @return string|null The concrete type, or null if not found
     * @throws ReflectionException | LogicException
     */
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

    /**
     * @return DateInterval|null The timeout or null for the framework default
     */
    public function getIdleTimeout(): DateInterval|null
    {
        return $this->idleTimeout ?? null;
    }

    /**
     * @return DateInterval|null The interval or null for the framework default
     */
    public function getScanInterval(): DateInterval|null
    {
        return $this->scanInterval ?? null;
    }

    /**
     * @return DateInterval|null The timeout or null for the framework default
     */
    public function getDrainTimeout(): DateInterval|null
    {
        return $this->drainTimeout ?? null;
    }

    /**
     * @return bool|null Whether draining is enabled, or null for the framework default
     */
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
    public function serialize(mixed $value, ISerializer $serializer): array
    {
        return array_merge(
            [
                'entities' => $this->getSupportedActors(),
            ],
            $this->idleTimeout ? ['actorIdleTimeout' => Formats::normalizeInterval($this->idleTimeout)] : [],
            $this->scanInterval ? ['actorScanInterval' => Formats::normalizeInterval($this->scanInterval)] : [],
            $this->drainTimeout
                ? [
                    'drainOngoingCallTimeout' => Formats::normalizeInterval($this->drainTimeout),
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
