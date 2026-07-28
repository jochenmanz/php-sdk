<?php

namespace Fixtures;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorState;
use Dapr\Actors\IActor;
use Dapr\Client\Handlers\ActorHandler;
use Psr\Log\LoggerInterface;

interface IBrokenActor extends IActor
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

class BrokenActorWithState extends Actor implements IActor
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
