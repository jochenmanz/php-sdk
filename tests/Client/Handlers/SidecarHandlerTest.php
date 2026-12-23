<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Tests\DaprTests;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

class SidecarHandlerTest extends DaprTests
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

        $handler->awaitStarted(retryIntervalMs: 0, maxAttempts: 3);

        self::assertCount(2, $container->history);
        foreach ($container->history as $call) {
            self::assertSame('GET', $call['request']->getMethod());
            self::assertSame('/v1.0/healthz/outbound', $call['request']->getUri()->getPath());
        }
    }

    public function testAwaitSidecarStartedThrowsOnTimeout(): void
    {
        $this->expectException(\Dapr\Exceptions\SidecarUnavailable::class);
        $this->expectExceptionMessage('Sidecar did not become healthy after 2 attempts');

        $container = $this->getHttpClientStack([
            new Response(500),
            new Response(500),
        ]);
        $handler = $this->getNewSidecarHandler($container->client);

        $handler->awaitStarted(retryIntervalMs: 0, maxAttempts: 2);
    }

    public function testNegativeRetryIntervalIsRejectedWithoutRequests(): void
    {
        $container = $this->getHttpClientStack();
        try {
            $this->getNewSidecarHandler($container->client)->awaitStarted(retryIntervalMs: -1);
            self::fail('Expected ValueError');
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

    public function testAFailedWaitDoesNotPauseAfterItsLastProbeAndProbesAtLeastOnce(): void
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(500), new \GuzzleHttp\Psr7\Response(500)]);
        $handler = $this->getNewSidecarHandler($container->client);
        $started = hrtime(true);

        try {
            $handler->awaitStarted(retryIntervalMs: 300, maxAttempts: 1);
            self::fail('Expected SidecarUnavailable when sidecar never becomes healthy');
        } catch (\Dapr\Exceptions\SidecarUnavailable) {
        }

        self::assertLessThan(0.25, (hrtime(true) - $started) / 1e9, 'Should not pause after the last probe');
        self::assertCount(1, $container->history);
        try {
            $handler->awaitStarted(retryIntervalMs: 0, maxAttempts: 0);
        } catch (\Dapr\Exceptions\SidecarUnavailable) {
        }
        self::assertCount(2, $container->history, 'maxAttempts: 0 still probes once');
    }

    public function testAFailedShutdownIsLoggedWithItsReason(): void
    {
        $stack = $this->getHttpClientStack([new Response(500, body: '{"errorCode":"ERR","message":"still busy"}')]);
        $logger = new \Dapr\Tests\Fixtures\AppCallback\RecordingLogger();

        new \Dapr\Client\Handlers\SidecarHandler(
            new \Dapr\Client\Transport\GuzzleTransport($stack->client),
            $logger,
        )->createShutdownHandler()();

        $this->assertSame('error', $logger->records[0][0] ?? null);
        $this->assertStringContainsString('still busy', $logger->records[0][2]['message']);
    }
}
