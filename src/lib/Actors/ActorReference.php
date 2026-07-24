<?php

declare(strict_types=1);


namespace Dapr\Actors;

use Dapr\Actors\Attributes\DaprType;
use Dapr\Actors\Generators\ProxyFactory;
use Dapr\Deserialization\Deserializers\IDeserialize;
use Dapr\Deserialization\IDeserializer;
use Dapr\Serialization\ISerializer;
use Dapr\Serialization\Serializers\ISerialize;
use LogicException;
use ReflectionClass;

/**
 * Class ActorReference
 * @package Dapr\Actors
 */
final readonly class ActorReference implements IActorReference, ISerialize, IDeserialize
{
    public function __construct(
        private string $id,
        private string $actorType,
    ) {}

    /**
     * @inheritDoc
     */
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
        /**
         * @var DaprType|null $type_attribute
         */
        $typeAttribute = ($reflector->getAttributes(DaprType::class)[0] ?? null)?->newInstance();

        return $typeAttribute;
    }

    #[\Override]
    public static function deserialize(mixed $value, IDeserializer $deserializer): mixed
    {
        return new ActorReference(
            id: $value['ActorId'],
            actorType: $value['ActorType'],
        );
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function bind(string $interface, ProxyFactory $proxyFactory): mixed
    {
        return $proxyFactory->getGenerator($interface, $this->actorType)->getProxy($this->id);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getActorId(): string
    {
        return $this->id;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getActorType(): string
    {
        return $this->actorType;
    }

    /**
     * @param ActorReference $value
     * @param ISerializer $serializer
     *
     * @return array
     */
    #[\Override]
    public function serialize(mixed $value, ISerializer $serializer): array
    {
        return ['ActorId' => $value->id, 'ActorType' => $value->actorType];
    }
}
