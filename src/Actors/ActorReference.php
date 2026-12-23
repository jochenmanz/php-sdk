<?php

declare(strict_types=1);

namespace Dapr\Actors;

use LogicException;

final readonly class ActorReference implements \JsonSerializable
{
    public function __construct(
        private string $id,
        private string $actorType,
    ) {}

    public static function get(mixed $actor): self
    {
        if (!$actor instanceof Actor) {
            throw new LogicException('Actor must implement Actor');
        }

        // @mago-expect analysis:mixed-assignment — Actor::getId() is intentionally mixed; preserve the null check and existing string cast.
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

    public function getActorId(): string
    {
        return $this->id;
    }

    public function getActorType(): string
    {
        return $this->actorType;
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
