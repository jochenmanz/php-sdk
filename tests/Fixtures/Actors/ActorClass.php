<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

use Dapr\Actors\AbstractActor;
use JetBrains\PhpStorm\Pure;

class ActorClass extends AbstractActor implements ITestActor
{
    #[Pure] public function __construct(protected string $id, private readonly TestActorState $state)
    {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'TestActor';
    }

    public function aFunction($value): array
    {
        $this->state->value = $value;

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
