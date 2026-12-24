<?php

declare(strict_types=1);

namespace Dapr\Tests;

use Dapr\Tests\Mocks\MockTransport;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Tests\Mocks\MockedHttpClientContainer;
use PHPUnit\Framework\TestCase;

abstract class DaprTests extends TestCase
{
    public function assertRequestMethod(string $expectedMethod, \GuzzleHttp\Psr7\Request $request): void
    {
        $this->assertSame($expectedMethod, $request->getMethod());
    }

    public function assertRequestUri(string $expectedUri, \GuzzleHttp\Psr7\Request $request): void
    {
        $this->assertSame($expectedUri, $request->getUri()->getPath());
    }

    public function assertRequestBody(string $body, \GuzzleHttp\Psr7\Request $request): void
    {
        $this->assertSame($body, $request->getBody()->getContents());
    }

    protected function getHttpClientStack(
        array $responseQueue = [],
        array|null &$history = null,
    ): MockedHttpClientContainer {
        $container = new MockedHttpClientContainer();
        $container->client = new MockTransport($responseQueue, $container->history);
        $history = &$container->history;

        return $container;
    }

    protected function getNewActorHandler(SidecarTransport $httpClient): ActorHandler
    {
        return new ActorHandler($httpClient, new ReentrancyTokenContext());
    }

    protected function getNewStateHandler(SidecarTransport $httpClient): StateHandler
    {
        return new StateHandler($httpClient);
    }
}
