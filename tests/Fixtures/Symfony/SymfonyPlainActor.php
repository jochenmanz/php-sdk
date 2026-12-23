<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

use Dapr\Actors\AbstractActor;

final class SymfonyPlainActor extends AbstractActor
{
    #[\Override]
    public function getType(): string
    {
        return 'Plain';
    }
}
