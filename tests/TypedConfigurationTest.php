<?php

use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Psr\Log\LogLevel;

require_once __DIR__ . '/DaprTests.php';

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
        $request = $this->createStub(\Dapr\Middleware\IRequestMiddleware::class);
        $response = $this->createStub(\Dapr\Middleware\IResponseMiddleware::class);

        $config = new HttpMiddlewareConfiguration(
            requestMiddleware: [$request],
            responseMiddleware: [$response],
        );

        $this->assertSame([$request], $config->requestMiddleware);
        $this->assertSame([$response], $config->responseMiddleware);
    }

    public function testPubSubConfigurationDefaults()
    {
        $config = new PubSubConfiguration();
        $this->assertSame('pubsub', $config->default);
        $this->assertSame([], $config->subscriptions);
    }

    public function testPubSubConfigurationCustom()
    {
        $sub = new \Dapr\PubSub\Subscription('my-pubsub', 'orders', '/dapr/orders');
        $config = new PubSubConfiguration(default: 'my-pubsub', subscriptions: [$sub]);

        $this->assertSame('my-pubsub', $config->default);
        $this->assertCount(1, $config->subscriptions);
        $this->assertSame($sub, $config->subscriptions[0]);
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

    public function testEmptyDefaultPubsub(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Default pubsub name cannot be empty');
        new PubSubConfiguration(default: '');
    }

    public function testInvalidSubscription(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Subscription at index 0 must be an instance of');
        new PubSubConfiguration(subscriptions: [new \stdClass()]);
    }

    public function testTypedConfigsAreWiredInContainer()
    {
        $middlewareConfig = $this->resolve(HttpMiddlewareConfiguration::class);
        $pubsubConfig = $this->resolve(PubSubConfiguration::class);

        $this->assertInstanceOf(HttpMiddlewareConfiguration::class, $middlewareConfig);
        $this->assertInstanceOf(PubSubConfiguration::class, $pubsubConfig);

        $this->assertCount(3, $middlewareConfig->requestMiddleware);
        $this->assertCount(2, $middlewareConfig->responseMiddleware);
        $actorToken = $this->resolve(\Dapr\Middleware\Defaults\ActorToken::class);
        $this->assertContains($actorToken, $middlewareConfig->requestMiddleware);
        $this->assertContains($actorToken, $middlewareConfig->responseMiddleware);
        $this->assertSame('pubsub', $pubsubConfig->default);
    }
}
