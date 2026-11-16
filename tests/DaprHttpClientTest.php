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
            ['User-Agent' => 'DaprPHPSDK/v2.0', 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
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

    public function testSidecarClientBoundsTheConnectionAndOptionallyTheCall(): void
    {
        self::assertSame(DaprHttpClient::DEFAULT_CONNECT_TIMEOUT, DaprHttpClient::sidecar()->getConfig('connect_timeout'));
        self::assertSame(DaprHttpClient::DEFAULT_TIMEOUT, DaprHttpClient::sidecar()->getConfig('timeout'));
        self::assertNull(DaprHttpClient::sidecar(timeout: null)->getConfig('timeout'));
        self::assertSame(2.5, DaprHttpClient::sidecar(timeout: 2.5)->getConfig('timeout'));
    }

    public function testEnvironmentEndpointWinsOverThePort(): void
    {
        putenv('DAPR_HTTP_PORT=3999');
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com:8443/');
        try {
            self::assertSame('https://dapr.example.com:8443', (string) DaprHttpClient::fromEnvironment()->getConfig('base_uri'));
            putenv('DAPR_HTTP_ENDPOINT');
            self::assertSame('http://localhost:3999', (string) DaprHttpClient::fromEnvironment()->getConfig('base_uri'));
        } finally {
            putenv('DAPR_HTTP_ENDPOINT');
            putenv('DAPR_HTTP_PORT');
        }
    }

    public function testALoggerRecordsEveryCall(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ' ' . strtr((string) $message, [
                    '{method}' => $context['method'] ?? '',
                    '{uri}' => $context['uri'] ?? '',
                    '{status}' => (string) ($context['status'] ?? ''),
                ]);
            }
        };
        $client = DaprHttpClient::sidecar(logger: $logger);
        $mock = new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(204)]);
        /** @var \GuzzleHttp\HandlerStack $stack */
        $stack = $client->getConfig('handler');
        $stack->setHandler($mock);

        $client->get('/v1.0/healthz');

        self::assertCount(1, $logger->lines);
        self::assertStringStartsWith('debug Dapr GET /v1.0/healthz answered 204', $logger->lines[0]);
    }

    public function testRetriesRepeatOnlyCallsThatAreSafeToRepeat(): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(503),
            new \GuzzleHttp\Psr7\Response(503),
            new \GuzzleHttp\Psr7\Response(200, body: '"ok"'),
            new \GuzzleHttp\Psr7\Response(503),
        ]);
        /** @var \GuzzleHttp\HandlerStack $stack */
        $stack = $client->getConfig('handler');
        $stack->setHandler($mock);

        self::assertSame('"ok"', (string) $client->get('/v1.0/state/s/k')->getBody());
        self::assertSame(1, $mock->count());

        $this->expectException(\GuzzleHttp\Exception\ServerException::class);
        $client->post('/v1.0/publish/p/t');
    }

    /** @return iterable<string, array{string, string}> */
    public static function effectfulCalls(): iterable
    {
        yield 'service invocation' => ['PUT', '/v1.0/invoke/orders/method/charge'];
        yield 'binding operation' => ['PUT', '/v1.0/bindings/orders'];
        yield 'actor without arguments' => ['GET', '/v1.0/actors/Cart/one/method/charge'];
        yield 'actor with arguments' => ['PUT', '/v1.0/actors/Cart/one/method/charge'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('effectfulCalls')]
    public function testEffectfulCallsAreNeverRetried(string $method, string $path): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $mock = new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(503), new \GuzzleHttp\Psr7\Response(200)]);
        /** @var \GuzzleHttp\HandlerStack $stack */
        $stack = $client->getConfig('handler');
        $stack->setHandler($mock);

        try {
            $client->request($method, $path);
            self::fail('expected the 503');
        } catch (\GuzzleHttp\Exception\ServerException) {
            self::assertSame(1, $mock->count(), 'the second response was not requested');
        }
    }
}
