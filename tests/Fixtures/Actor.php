<?php

namespace Dapr\Tests\Fixtures;

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorState;
use Dapr\Deserialization\Attributes\ArrayOf;
use Dapr\Deserialization\Attributes\AsClass;
use JetBrains\PhpStorm\Pure;
use Dapr\Tests\Fixtures\SimpleObject;

#[\Dapr\Actors\Attributes\ActorInterface]
interface ITestActor
{
    #[ArrayOf('string')]
    public function aFunction(
        #[AsClass(SimpleObject::class)] $value
    ): array;

    public function emptyFunc();
}

class TestActorState extends ActorState
{
    public function __construct(
        \Dapr\Client\Handlers\ActorHandler $actorHandler,
        \Psr\Log\LoggerInterface $logger,
    ) {
        parent::__construct($actorHandler, $logger);
    }

    public string $value = "";
}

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

class ActivationCountingActor extends ActorClass
{
    public static int $activationCount = 0;
    public string $initialized;

    #[\Override]
    public function onActivation(): void
    {
        self::$activationCount++;
        $this->initialized = 'ready';
    }
}
