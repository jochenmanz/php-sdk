<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

final class SeamState
{
    public ?SeamText $value = null;

    public ?string $secondary = null;
}
