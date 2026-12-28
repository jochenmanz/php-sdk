<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\InvocationHandler;

final class EchoInvocationHandler implements InvocationHandler
{
    /** @return array{string, string, array<string, string>} */
    #[\Override]
    public function handle(InvocationEvent $event): array
    {
        return [$event->httpMethod, $event->method, $event->parameters];
    }
}
