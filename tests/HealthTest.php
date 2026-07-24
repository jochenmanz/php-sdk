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
        $client = $this->getNewClientWithHttp($container->client);
        $this->assertTrue($client->isDaprHealthy());
        $request = $container->history[0]['request'];
        $this->assertRequestUri('/v1.0/healthz', $request);
    }

    public function testIsNotHealthy() {
        $container = $this->getHttpClientStack(
            [
                new Response(500)
            ]
        );
        $client = $this->getNewClientWithHttp($container->client);
        $this->assertFalse($client->isDaprHealthy());
        $request = $container->history[0]['request'];
        $this->assertRequestUri('/v1.0/healthz', $request);
    }

    public function testTimeout() {
        $container = $this->getHttpClientStack(
            [
                new RequestException('timed out', new Request('GET', 'test'))
            ]
        );
        $client = $this->getNewClientWithHttp($container->client);
        $this->assertFalse($client->isDaprHealthy());
        $request = $container->history[0]['request'];
        $this->assertRequestUri('/v1.0/healthz', $request);
    }
}
