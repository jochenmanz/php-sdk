<?php

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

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
            new Response(204),
        ]);
        $handler = $this->getNewSidecarHandler($container->client);

        $handler->awaitSidecarStarted(retryIntervalMs: 0, maxRetries: 3);

        $this->assertTrue(true);
    }

    public function testAwaitSidecarStartedThrowsOnTimeout(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Sidecar did not become healthy after 2 retries');

        $container = $this->getHttpClientStack([
            new Response(500),
            new Response(500),
        ]);
        $handler = $this->getNewSidecarHandler($container->client);

        $handler->awaitSidecarStarted(retryIntervalMs: 0, maxRetries: 2);
    }
}
