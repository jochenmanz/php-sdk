<?php

use Dapr\AppConfiguration;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Psr\Log\LogLevel;

require_once __DIR__ . '/DaprTests.php';

class TypedConfigurationTest extends DaprTests
{
    public function testAppConfigurationDefaults()
    {
        $config = new AppConfiguration();
        $this->assertSame('3500', $config->port);
        $this->assertSame(LogLevel::WARNING, $config->logLevel);
    }

    public function testAppConfigurationCustom()
    {
        $config = new AppConfiguration(port: '4000', logLevel: LogLevel::DEBUG);
        $this->assertSame('4000', $config->port);
        $this->assertSame(LogLevel::DEBUG, $config->logLevel);
    }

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

    public function testTypedConfigsAreWiredInContainer()
    {
        $appConfig = $this->container->get(AppConfiguration::class);
        $middlewareConfig = $this->container->get(HttpMiddlewareConfiguration::class);
        $pubsubConfig = $this->container->get(PubSubConfiguration::class);

        $this->assertInstanceOf(AppConfiguration::class, $appConfig);
        $this->assertInstanceOf(HttpMiddlewareConfiguration::class, $middlewareConfig);
        $this->assertInstanceOf(PubSubConfiguration::class, $pubsubConfig);

        $this->assertSame(LogLevel::EMERGENCY, $appConfig->logLevel);
        $this->assertCount(2, $middlewareConfig->requestMiddleware);
        $this->assertCount(2, $middlewareConfig->responseMiddleware);
        $this->assertSame('pubsub', $pubsubConfig->default);
    }
}
