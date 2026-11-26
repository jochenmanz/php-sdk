<?php

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

/**
 * Class HealthTest
 */
class HealthTest extends DaprTests
{
    public function testIsHealthy()
    {
        $container = $this->getHttpClientStack(
            [
                new Response(204)
            ]
        );
        $handler = $this->getNewSidecarHandler($container->client);
        $this->assertTrue($handler->isHealthy());
        $request = $container->history[0]['request'];
        $this->assertRequestUri('/v1.0/healthz', $request);
    }

    public function testIsNotHealthy() {
        $container = $this->getHttpClientStack(
            [
                new Response(500)
            ]
        );
        $handler = $this->getNewSidecarHandler($container->client);
        $this->assertFalse($handler->isHealthy());
        $request = $container->history[0]['request'];
        $this->assertRequestUri('/v1.0/healthz', $request);
    }

    public function testTimeout() {
        $container = $this->getHttpClientStack(
            [
                new RequestException('timed out', new Request('GET', 'test'))
            ]
        );
        $handler = $this->getNewSidecarHandler($container->client);
        $this->assertFalse($handler->isHealthy());
        $request = $container->history[0]['request'];
        $this->assertRequestUri('/v1.0/healthz', $request);
    }

    public function testAwaitSidecarStartedReturnsWhenHealthy(): void
    {
        $container = $this->getHttpClientStack([
            new Response(500),
            new Response(204),
        ]);
        $handler = $this->getNewSidecarHandler($container->client);

        $handler->awaitSidecarStarted(retryIntervalMs: 0, maxRetries: 3);

        self::assertCount(2, $container->history);
        foreach ($container->history as $call) {
            self::assertSame('GET', $call['request']->getMethod());
            self::assertSame('/v1.0/healthz', $call['request']->getUri()->getPath());
        }
    }

    public function testAwaitSidecarStartedThrowsOnTimeout(): void
    {
        $this->expectException(\Dapr\Exceptions\SidecarUnavailable::class);
        $this->expectExceptionMessage('Sidecar did not become healthy after 2 retries');

        $container = $this->getHttpClientStack([
            new Response(500),
            new Response(500),
        ]);
        $handler = $this->getNewSidecarHandler($container->client);

        $handler->awaitSidecarStarted(retryIntervalMs: 0, maxRetries: 2);
    }

    public function testNegativeRetryIntervalIsRejectedWithoutRequests(): void
    {
        $container = $this->getHttpClientStack();
        try {
            $this->getNewSidecarHandler($container->client)->awaitSidecarStarted(retryIntervalMs: -1);
            self::fail('Expected a ValueError');
        } catch (\ValueError) {
            self::assertCount(0, $container->history);
        }
    }

    public function testShutdownHandlerPostsToSidecar(): void
    {
        $container = $this->getHttpClientStack([new Response(204)]);
        ($this->getNewSidecarHandler($container->client)->createShutdownHandler())();
        self::assertCount(1, $container->history);
        self::assertSame('POST', $container->history[0]['request']->getMethod());
        self::assertSame('/v1.0/shutdown', $container->history[0]['request']->getUri()->getPath());
    }
}
