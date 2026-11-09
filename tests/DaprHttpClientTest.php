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
}
