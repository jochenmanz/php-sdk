<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

final class MockedHttpClientContainer
{
    public MockTransport $client;

    /** @var list<array{request: \GuzzleHttp\Psr7\Request, options: array<string, mixed>}> */
    public array $history = [];
}
