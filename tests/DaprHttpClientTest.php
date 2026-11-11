<?php

declare(strict_types=1);

use Dapr\Client\DaprHttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class DaprHttpClientTest extends TestCase
{
    private string|false $originalToken;

    protected function setUp(): void
    {
        $this->originalToken = getenv('DAPR_API_TOKEN');
    }

    protected function tearDown(): void
    {
        if ($this->originalToken === false) {
            putenv('DAPR_API_TOKEN');
            return;
        }

        putenv('DAPR_API_TOKEN=' . $this->originalToken);
    }

    public function testConfiguredTokenIsSentWithRequests(): void
    {
        putenv('DAPR_API_TOKEN=test-token');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(204)]));
        $stack->push(\GuzzleHttp\Middleware::history($history));

        DaprHttpClient::create(['handler' => $stack])->get('/v1.0/healthz');

        self::assertSame(['test-token'], $history[0]['request']->getHeader('dapr-api-token'));
    }

    public function testUnsetTokenDoesNotAddAHeader(): void
    {
        putenv('DAPR_API_TOKEN');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(204)]));
        $stack->push(\GuzzleHttp\Middleware::history($history));

        DaprHttpClient::create(['handler' => $stack])->get('/v1.0/healthz');

        self::assertFalse($history[0]['request']->hasHeader('dapr-api-token'));
    }

    public function testSidecarClientTargetsTheDaprHttpPortOnLocalhostWithJsonHeaders(): void
    {
        putenv('DAPR_API_TOKEN');

        $client = DaprHttpClient::sidecar(3501);

        self::assertSame('http://localhost:3501', (string) $client->getConfig('base_uri'));
        self::assertFalse($client->getConfig('allow_redirects'));
        self::assertSame(
            ['User-Agent' => 'DaprPHPSDK/v1.2', 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
            $client->getConfig('headers'),
        );
    }

    public function testSidecarClientFallsBackToDaprsDefaultPortWhenNoneIsConfigured(): void
    {
        self::assertSame('http://localhost:3500', (string) DaprHttpClient::sidecar()->getConfig('base_uri'));
        self::assertSame('http://localhost:3500', (string) DaprHttpClient::sidecar(null)->getConfig('base_uri'));
        self::assertSame('http://localhost:3500', (string) DaprHttpClient::sidecar('')->getConfig('base_uri'));
    }

    public function testSidecarClientStillSendsTheConfiguredApiToken(): void
    {
        putenv('DAPR_API_TOKEN=test-token');

        self::assertSame('test-token', DaprHttpClient::sidecar()->getConfig('headers')['dapr-api-token']);
    }
}
