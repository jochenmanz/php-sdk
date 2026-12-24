<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

use Dapr\Actors\Actor;

final class SymfonyBridgeActor extends Actor implements SymfonyBridgeActorApi
{
    #[\Override]
    public function getType(): string
    {
        return 'Bridge';
    }

    public function run(): string
    {
        return $this->getId();
    }
}
