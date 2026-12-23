<?php

namespace Dapr\Tests\Client\Handlers;

use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Tests\DaprTests;
use Psr\Log\LogLevel;

class TypedConfigurationTest extends DaprTests
{
    public function testHttpMiddlewareConfigurationDefaults()
    {
        $config = new HttpMiddlewareConfiguration();
        $this->assertSame([], $config->requestMiddleware);
        $this->assertSame([], $config->responseMiddleware);
    }

    public function testHttpMiddlewareConfigurationWithMiddleware()
    {
        $request = $this->createStub(\Dapr\Middleware\RequestMiddleware::class);
        $response = $this->createStub(\Dapr\Middleware\ResponseMiddleware::class);

        $config = new HttpMiddlewareConfiguration(
            requestMiddleware: [$request],
            responseMiddleware: [$response],
        );

        $this->assertSame([$request], $config->requestMiddleware);
        $this->assertSame([$response], $config->responseMiddleware);
    }

    public function testInvalidRequestMiddleware(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Request middleware at index 0 must implement');
        new HttpMiddlewareConfiguration(requestMiddleware: [new \stdClass()]);
    }

    public function testInvalidResponseMiddleware(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Response middleware at index 0 must implement');
        new HttpMiddlewareConfiguration(responseMiddleware: [new \stdClass()]);
    }

    public function testTypedConfigsAreWiredInContainer()
    {
        $middlewareConfig = $this->resolve(HttpMiddlewareConfiguration::class);

        $this->assertInstanceOf(HttpMiddlewareConfiguration::class, $middlewareConfig);

        $this->assertCount(3, $middlewareConfig->requestMiddleware);
        $this->assertCount(2, $middlewareConfig->responseMiddleware);
        $actorToken = $this->resolve(\Dapr\Middleware\Defaults\ActorToken::class);
        $this->assertContains($actorToken, $middlewareConfig->requestMiddleware);
        $this->assertContains($actorToken, $middlewareConfig->responseMiddleware);
    }
}
