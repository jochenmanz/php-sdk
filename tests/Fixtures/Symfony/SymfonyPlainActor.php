<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

use Dapr\Actors\Actor;

final class SymfonyPlainActor extends Actor
{
    #[\Override]
    public function getType(): string
    {
        return 'Plain';
    }
}
