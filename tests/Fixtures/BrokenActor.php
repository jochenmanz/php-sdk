<?php

namespace Dapr\Tests\Fixtures;

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorState;
use Dapr\Actors\Actor;
use Dapr\Client\Handlers\ActorHandler;
use Psr\Log\LoggerInterface;

interface IBrokenActor extends Actor
{
}

class BrokenActor
{
}

class BrokenActorState extends ActorState
{
    public function __construct(
        ActorHandler $actorHandler,
        LoggerInterface $logger,
        private string $cannotResolve,
    ) {
        parent::__construct($actorHandler, $logger);
    }
}

class BrokenActorWithState extends AbstractActor implements Actor
{
    public function __construct(protected string $id, private BrokenActorState $state)
    {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'BrokenState';
    }

    function getId(): string
    {
        return $this->id;
    }
}
