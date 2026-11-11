<?php

declare(strict_types=1);

namespace Dapr\Actors;

use LogicException;

final readonly class ActorReference implements IActorReference, \JsonSerializable
{
    public function __construct(
        private string $id,
        private string $actorType,
    ) {}

    #[\Override]
    public static function get(mixed $actor): IActorReference
    {
        if (!$actor instanceof IActor) {
            throw new LogicException('Actor must implement IActor');
        }

        // @mago-expect analysis:mixed-assignment — IActor::getId() is intentionally mixed; preserve the null check and existing string cast.
        $id = $actor->getId();
        if ($id === null) {
            throw new LogicException('Actor must have an id');
        }

        return new self(id: (string) $id, actorType: $actor->getType());
    }

    /**
     * @param array{ActorId: string, ActorType: string} $data
     */
    public static function fromArray(array $data): self
    {
        return new self(id: $data['ActorId'], actorType: $data['ActorType']);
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
