<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;

class MockedHttpClientContainer
{
    public array $history = [];
    public HandlerStack $handlerStack;
    public MockHandler $mock;
    public Client $client;
}
