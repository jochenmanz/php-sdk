<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

use Dapr\Actors\ActorState;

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
