<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Dapr\AppCallback\HandlerResolver;

final class CountingResolver implements HandlerResolver
{
    /** @var list<string> */
    public array $requested = [];

    public function __construct(
        private readonly object $handler,
    ) {}

    #[\Override]
    public function resolve(string $id): object
    {
        $this->requested[] = $id;

        return $this->handler;
    }
}
