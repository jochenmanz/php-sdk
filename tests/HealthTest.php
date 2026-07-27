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
}
