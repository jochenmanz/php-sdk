<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Dapr\Actors\Actor;

final class SeamActor extends Actor
{
    private readonly string $actorKey;

    public function __construct(
        string $id,
        private readonly ?ActorWorld $world = null,
        private readonly ?Seams $seams = null,
        private readonly string $declaredType = 'SeamActor',
        private readonly int $generation = 0,
        ?string $actorKey = null,
    ) {
        parent::__construct($id);
        $this->actorKey = $actorKey ?? ActorWorld::keyFor($this->declaredType, $id);
    }

    #[\Override]
    public function getType(): string
    {
        $this->seams?->point(Seams::ACTOR_GET_TYPE, [
            'key' => $this->actorKey,
            'type' => $this->declaredType,
            'generation' => $this->generation,
        ]);

        return $this->declaredType;
    }

    #[\Override]
    public function getId(): string
    {
        $this->seams?->point(Seams::ACTOR_GET_ID, [
            'key' => $this->actorKey,
            'id' => $this->id,
            'generation' => $this->generation,
        ]);

        return $this->id;
    }

    #[\Override]
    public function onActivation(): void
    {
        $this->world?->recordHook(
            'onActivation',
            $this->actorKey,
            $this->generation,
            ScheduleSession::currentFiberName(),
        );
        $this->seams?->point(Seams::ACTOR_ON_ACTIVATION, [
            'key' => $this->actorKey,
            'generation' => $this->generation,
        ]);
    }

    #[\Override]
    public function onDeactivation(): void
    {
        $this->world?->recordHook(
            'onDeactivation',
            $this->actorKey,
            $this->generation,
            ScheduleSession::currentFiberName(),
        );
        $this->seams?->point(Seams::ACTOR_ON_DEACTIVATION, [
            'key' => $this->actorKey,
            'generation' => $this->generation,
        ]);
    }

    public function generation(): int
    {
        return $this->generation;
    }

    public function declaredType(): string
    {
        return $this->declaredType;
    }

    public function rawId(): string
    {
        return $this->id;
    }

    public function actorKey(): string
    {
        return $this->actorKey;
    }

    public function writeValue(string $value): void
    {
        $this->recordWrite('value', ['text' => $value]);
        $this->state(SeamState::class)->value = new SeamText($value);
    }

    public function writeSecondary(string $value): void
    {
        $this->recordWrite('secondary', $value);
        $this->state(SeamState::class)->secondary = $value;
    }

    public function readValue(): ?string
    {
        return $this->state(SeamState::class)->value?->text;
    }

    private function recordWrite(string $property, mixed $value): void
    {
        $this->world?->recordStateWrite($this->actorKey, $property, $value, ScheduleSession::currentFiberName());
    }
}
