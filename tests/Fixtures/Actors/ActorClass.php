<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

use Dapr\Actors\Actor;

class ActorClass extends Actor implements ITestActor
{
    public function getType(): string
    {
        return 'TestActor';
    }

    public function aFunction($value): array
    {
        $this->state(TestActorState::class)->value = $value;

        return [$value];
    }

    public function emptyFunc()
    {
        return true;
    }
}
