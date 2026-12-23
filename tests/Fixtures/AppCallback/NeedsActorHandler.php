<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Dapr\Client\Handlers\ActorHandler;

final readonly class NeedsActorHandler
{
    public function __construct(
        public ActorHandler $actors,
    ) {}
}
