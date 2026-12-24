<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

use Dapr\Actors\Actor;
use JetBrains\PhpStorm\Pure;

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

    #[\Override]
    function getId(): string
    {
        return $this->id;
    }

    public function emptyFunc()
    {
        return true;
    }
}
