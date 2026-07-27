<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Attributes\DaprType;
use Dapr\Actors\Generators\ProxyFactory;
use LogicException;
use ReflectionClass;

final readonly class ActorReference implements IActorReference, \JsonSerializable
{
    public function __construct(
        private string $id,
        private string $actorType,
    ) {}

    #[\Override]
    public static function get(mixed $actor): IActorReference
    {
        $id = $actor?->getId();

        if ($id === null) {
            throw new LogicException('actor(proxy) must implement getId()');
        }

        $detectedDaprType = self::getDaprType($actor);

        $daprType = $actor->DAPR_TYPE ?? $detectedDaprType?->type;

        if ($daprType === null) {
            throw new LogicException('Missing DaprType attribute on ' . $actor::class);
        }

        return new self(
            id: $id,
            actorType: $daprType,
        );
    }

    private static function getDaprType(object|string $type): DaprType|null
    {
        $reflector = new ReflectionClass($type);
        /** @var DaprType|null $type_attribute */
        $typeAttribute = ($reflector->getAttributes(DaprType::class)[0] ?? null)?->newInstance();

        return $typeAttribute;
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['ActorId'],
            actorType: $data['ActorType'],
        );
    }

    #[\Override]
    public function bind(string $interface, ProxyFactory $proxyFactory): mixed
    {
        return $proxyFactory->getGenerator($interface, $this->actorType)->getProxy($this->id);
    }

    #[\Override]
    public function getActorId(): string
    {
        return $this->id;
    }

    #[\Override]
    public function getActorType(): string
    {
        return $this->actorType;
    }

    #[\Override]
    public function jsonSerialize(): array
    {
        return ['ActorId' => $this->id, 'ActorType' => $this->actorType];
    }
}
