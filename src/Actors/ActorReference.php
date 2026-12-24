<?php

declare(strict_types=1);

namespace Dapr\Actors;

final readonly class ActorReference implements \JsonSerializable
{
    public function __construct(
        public string $id,
        public string $actorType,
    ) {}

    /** @internal */
    public static function get(Actor $actor): self
    {
        return new self(id: $actor->getId(), actorType: $actor->getType());
    }

    /**
     * @internal
     *
     * @param array{ActorId: string, ActorType: string} $data
     */
    public static function fromArray(array $data): self
    {
        return new self(id: $data['ActorId'], actorType: $data['ActorType']);
    }

    /**
     * @return array{ActorId: string, ActorType: string}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['ActorId' => $this->id, 'ActorType' => $this->actorType];
    }
}
