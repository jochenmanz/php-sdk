<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Reminder;

final class HostedOverriddenInitActor implements Actor, HostedOverriddenInitActorApi
{
    use ActorTrait {
        init as private sdkInit;
    }

    public static int $inits = 0;

    public function __construct(
        private string $id,
    ) {}

    public function init(mixed ...$anything): void
    {
        ++self::$inits;
    }

    #[\Override]
    public function getType(): string
    {
        return 'HostedOverriddenInit';
    }

    #[\Override]
    public function getId(): mixed
    {
        return $this->id;
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void {}

    #[\Override]
    public function onActivation(): void {}

    #[\Override]
    public function onDeactivation(): void {}

    public function helpersBound(): bool
    {
        return isset($this->actorHandler) || isset($this->reference);
    }
}
