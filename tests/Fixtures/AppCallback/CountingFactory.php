<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Dapr\Actors\ObjectFactory;

final class CountingFactory implements ObjectFactory
{
    /** @var list<string> */
    public array $requested = [];

    public function __construct(
        private readonly object $handler,
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        $this->requested[] = $class;

        return $this->handler;
    }
}
