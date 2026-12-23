<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

use Dapr\Actors\ActorState;
use Dapr\Client\Handlers\ActorHandler;
use Psr\Log\LoggerInterface;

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
