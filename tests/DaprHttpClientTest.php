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

    public function testAuthenticatedRequestsDisableRedirectsAndWireDebugging(): void
    {
        putenv('DAPR_API_TOKEN=test-token');
        $mock = new MockHandler([new Response(204)]);
        $client = DaprHttpClient::create([
            'handler' => HandlerStack::create($mock),
            'allow_redirects' => true,
            'debug' => true,
        ]);

        self::assertFalse($client->getConfig('allow_redirects'));
        self::assertFalse($client->getConfig('debug'));
        $client->get('/v1.0/healthz', ['allow_redirects' => true, 'debug' => true]);
        self::assertFalse($mock->getLastOptions()['allow_redirects']);
        self::assertFalse($mock->getLastOptions()['debug']);
    }

    public function testUnauthenticatedClientCanOptIntoRedirects(): void
    {
        putenv('DAPR_API_TOKEN');
        self::assertFalse(DaprHttpClient::create([])->getConfig('allow_redirects'));
        self::assertNotFalse(DaprHttpClient::create(['allow_redirects' => true])->getConfig('allow_redirects'));
    }

    public function testDefaultHandlerKeepsGuzzleConnectionOptionsAndGuardsTokenRequests(): void
    {
        putenv('DAPR_API_TOKEN=test-token');
        $client = DaprHttpClient::create(['max_host_connections' => 2, 'max_total_connections' => 5]);
        $mock = new MockHandler([new Response(204)]);
        $client->getConfig('handler')->setHandler($mock);

        $client->get('/v1.0/healthz', ['allow_redirects' => true, 'debug' => true]);

        self::assertFalse($mock->getLastOptions()['allow_redirects']);
        self::assertFalse($mock->getLastOptions()['debug']);
    }

    public function testHttpConfigurationIgnoresAMalformedGrpcEndpoint(): void
    {
        $endpoint = getenv('DAPR_GRPC_ENDPOINT');
        putenv('DAPR_GRPC_ENDPOINT=https://');
        try {
            self::assertNotEmpty((string) DaprHttpClient::fromEnvironment()->getConfig('base_uri'));
            self::assertSame('http://localhost:3500', (string) DaprHttpClient::sidecar()->getConfig('base_uri'));
        } finally {
            putenv($endpoint === false ? 'DAPR_GRPC_ENDPOINT' : 'DAPR_GRPC_ENDPOINT=' . $endpoint);
        }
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
        self::assertSame(
            DaprHttpClient::DEFAULT_CONNECT_TIMEOUT,
            DaprHttpClient::sidecar()->getConfig('connect_timeout'),
        );
        self::assertSame(DaprHttpClient::DEFAULT_TIMEOUT, DaprHttpClient::sidecar()->getConfig('timeout'));
        self::assertNull(DaprHttpClient::sidecar(timeout: null)->getConfig('timeout'));
        self::assertSame(2.5, DaprHttpClient::sidecar(timeout: 2.5)->getConfig('timeout'));
    }

    public function testEnvironmentEndpointWinsOverThePort(): void
    {
        putenv('DAPR_HTTP_PORT=3999');
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com:8443/');
        try {
            self::assertSame(
                'https://dapr.example.com:8443',
                (string) DaprHttpClient::fromEnvironment()->getConfig('base_uri'),
            );
            putenv('DAPR_HTTP_ENDPOINT');
            self::assertSame(
                'http://localhost:3999',
                (string) DaprHttpClient::fromEnvironment()->getConfig('base_uri'),
            );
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
                $this->lines[] =
                    $level
                    . ' '
                    . strtr((string) $message, [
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

    /** @return iterable<string, array{string, bool, int}> the ETag, whether an answer arrived, the calls made */
    public static function deletes(): iterable
    {
        yield 'conditional, no answer' => ['e1', false, 1];
        yield 'conditional, refused with a 503' => ['e1', true, 2];
        yield 'unconditional, no answer' => ['', false, 2];
        yield 'unconditional, refused with a 503' => ['', true, 2];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deletes')]
    public function testAConditionalDeleteWhoseAnswerIsLostIsNotRepeated(string $etag, bool $answered, int $calls): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $sent = new \GuzzleHttp\Psr7\Request('DELETE', 'http://localhost/v1.0/state/store/key');
        $mock = new MockHandler([
            $answered ? new Response(503) : new \GuzzleHttp\Exception\ConnectException('connection reset', $sent),
            new Response(204),
        ]);
        $client->getConfig('handler')->setHandler($mock);
        $state = new \Dapr\Client\Handlers\StateHandler(new \Dapr\Client\Transport\GuzzleTransport($client));

        try {
            $state->delete('store', new \Dapr\Client\DeleteTransactionRequest('key', $etag));
            self::assertSame(2, $calls);
        } catch (\Dapr\Exceptions\SidecarUnavailable) {
            self::assertSame(1, $calls);
        }
        self::assertCount(2 - $calls, $mock);
    }

    public function testANonSeekableRequestBodyIsNotRetried(): void
    {
        $client = DaprHttpClient::sidecar(retries: 1);
        $mock = new MockHandler([new Response(503), new Response(204)]);
        $client->getConfig('handler')->setHandler($mock);

        $body = new \GuzzleHttp\Psr7\NoSeekStream(\GuzzleHttp\Psr7\Utils::streamFor('body'));
        $response = $client->put('/v1.0/state/store/key', ['body' => $body, 'http_errors' => false]);

        self::assertSame(503, $response->getStatusCode());
        self::assertCount(1, $mock);
    }

    /** @return iterable<string, array{string, string}> */
    public static function effectfulCalls(): iterable
    {
        yield 'service invocation' => ['PUT', '/v1.0/invoke/orders/method/charge'];
        yield 'binding operation' => ['PUT', '/v1.0/bindings/orders'];
        yield 'invocation behind a dot segment' => ['PUT', '/v1.0/state/../invoke/orders/method/charge'];
        yield 'invocation behind an encoded dot segment' => ['PUT', '/v1.0/state/%2E%2E/invoke/orders/method/charge'];
        yield 'invocation behind a doubled slash' => ['PUT', '/v1.0//invoke/orders/method/charge'];
        yield 'actor without arguments' => ['GET', '/v1.0/actors/Cart/one/method/charge'];
        yield 'actor with arguments' => ['PUT', '/v1.0/actors/Cart/one/method/charge'];
        // A registration creates a sidecar subscription; a lost answer would leave one the caller cannot unsubscribe
        yield 'configuration subscription' => ['GET', '/v1.0/configuration/config/subscribe'];
        yield 'alpha configuration subscription' => ['GET', '/v1.0-alpha1/configuration/config/subscribe'];
        // A repeated unsubscribe after a lost 200 gets "does not exist" and hides whether the first one worked
        yield 'configuration unsubscribe' => ['GET', '/v1.0/configuration/config/sub-1/unsubscribe'];
        yield 'alpha configuration unsubscribe' => ['GET', '/v1.0-alpha1/configuration/config/sub-1/unsubscribe'];
    }

    public function testAConfigurationRegistrationThroughRegisterIsSentOnce(): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $mock = new MockHandler([new Response(503), new Response(200, body: '{"id":"sub-1"}')]);
        /** @var HandlerStack $stack */
        $stack = $client->getConfig('handler');
        $stack->setHandler($mock);
        $configuration = new \Dapr\Client\Handlers\ConfigurationHandler(
            new \Dapr\Client\Transport\GuzzleTransport($client),
        );

        try {
            $configuration->register('team/config', ['key1']);
            self::fail('expected the 503');
        } catch (\Dapr\Exceptions\DaprException $e) {
            self::assertSame(503, $e->getStatusCode());
            self::assertSame(1, $mock->count(), 'the second response was not requested');
        }
    }

    public function testALostUnsubscribeAnswerIsReportedAndNotRetried(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            public array $context = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->context = $context;
            }
        };
        $client = DaprHttpClient::sidecar(retries: 2, logger: $logger);
        $sent = new \GuzzleHttp\Psr7\Request('GET', 'http://localhost/v1.0/configuration/config/sub-1/unsubscribe');
        $failureDetails = 'connection reset (synthetic diagnostic)';
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\ConnectException($failureDetails, $sent),
            new Response(500, body: '{"message":"subscription with id sub-1 does not exist"}'),
        ]);
        /** @var HandlerStack $stack */
        $stack = $client->getConfig('handler');
        $stack->setHandler($mock);
        $configuration = new \Dapr\Client\Handlers\ConfigurationHandler(
            new \Dapr\Client\Transport\GuzzleTransport($client),
        );

        try {
            $configuration->unsubscribe('team/config', 'sub-1');
            self::fail('expected the lost answer');
        } catch (\Dapr\Exceptions\SidecarUnavailable $e) {
            self::assertStringContainsString($failureDetails, $e->getMessage());
            self::assertSame(
                [
                    'method' => 'GET',
                    'uri' => '/v1.0/configuration/team%2Fconfig/sub-1/unsubscribe',
                    'status' => null,
                    'ms' => $logger->context['ms'],
                    'error' => \GuzzleHttp\Exception\ConnectException::class,
                ],
                $logger->context,
            );
            self::assertSame(1, $mock->count(), 'the second response was not requested');
            self::assertSame(
                '/v1.0/configuration/team%2Fconfig/sub-1/unsubscribe',
                $mock->getLastRequest()?->getUri()->getPath(),
            );
        }
    }

    public function testAConfigurationSubscriptionIsSentOnceAndFailsWithTheSidecarsError(): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $error = json_encode(['errorCode' => 'ERR_CONFIGURATION_SUBSCRIBE', 'message' => 'unavailable']);
        $mock = new MockHandler([new Response(503, body: $error), new Response(200)]);
        /** @var HandlerStack $stack */
        $stack = $client->getConfig('handler');
        $stack->setHandler($mock);
        $configuration = new \Dapr\Client\Handlers\ConfigurationHandler(
            new \Dapr\Client\Transport\GuzzleTransport($client),
        );

        try {
            $configuration->subscribe('team/config', static function (): void {}, ['key1']);
            self::fail('expected the 503');
        } catch (\Dapr\Exceptions\DaprException $e) {
            self::assertSame(503, $e->getStatusCode());
            self::assertSame('ERR_CONFIGURATION_SUBSCRIBE', $e->getDaprErrorCode());
            self::assertSame(1, $mock->count(), 'the second response was not requested');
            self::assertSame(
                '/v1.0/configuration/team%2Fconfig/subscribe',
                $mock->getLastRequest()?->getUri()->getPath(),
            );
        }
    }

    public function testAConfigurationReadIsStillRetried(): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $mock = new MockHandler([
            new Response(503),
            new Response(200, body: json_encode(['key1' => ['value' => 'v', 'version' => '1']])),
        ]);
        /** @var HandlerStack $stack */
        $stack = $client->getConfig('handler');
        $stack->setHandler($mock);
        $configuration = new \Dapr\Client\Handlers\ConfigurationHandler(
            new \Dapr\Client\Transport\GuzzleTransport($client),
        );

        self::assertSame('v', $configuration->get('team/config', ['key1'])['key1']->value);
        self::assertSame(0, $mock->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('effectfulCalls')]
    public function testEffectfulCallsAreNeverRetried(string $method, string $path): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(503),
            new \GuzzleHttp\Psr7\Response(200),
        ]);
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

    public function testAnIdempotentCallWithoutAResponseIsRetried(): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $request = new \GuzzleHttp\Psr7\Request('GET', '/v1.0/state/s/k');
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\NetworkTimeoutException('read timed out', $request),
            new \GuzzleHttp\Exception\NetworkException('connection reset by peer', $request),
            new Response(200, body: '"ok"'),
        ]);
        $client->getConfig('handler')->setHandler($mock);

        self::assertSame('"ok"', (string) $client->get('/v1.0/state/s/k')->getBody());
        self::assertSame(0, $mock->count());
    }

    public function testAPutWithoutAResponseIsRetriedWhenItsBodyCanBeRewound(): void
    {
        $client = DaprHttpClient::sidecar(retries: 1);
        $request = new \GuzzleHttp\Psr7\Request('PUT', '/v1.0/state/s/k');
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\NetworkTimeoutException('read timed out', $request),
            new Response(204),
        ]);
        $client->getConfig('handler')->setHandler($mock);

        self::assertSame(204, $client->put('/v1.0/state/s/k', ['body' => 'value'])->getStatusCode());
        self::assertSame(0, $mock->count());
    }

    public function testAPostThatTimedOutIsNotRetried(): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $request = new \GuzzleHttp\Psr7\Request('POST', '/v1.0/publish/p/t');
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\NetworkTimeoutException('read timed out', $request),
            new Response(204),
        ]);
        $client->getConfig('handler')->setHandler($mock);

        try {
            $client->post('/v1.0/publish/p/t');
            self::fail('expected the timeout');
        } catch (\GuzzleHttp\Exception\NetworkTimeoutException) {
            self::assertSame(1, $mock->count(), 'the second response was not requested');
        }
    }

    public function testAResponseThatTimedOutWhileArrivingIsNotRetried(): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $request = new \GuzzleHttp\Psr7\Request('GET', '/v1.0/state/s/k');
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\ResponseTimeoutException('body timed out', $request, new Response(200)),
            new Response(200, body: '"ok"'),
        ]);
        $client->getConfig('handler')->setHandler($mock);

        try {
            $client->get('/v1.0/state/s/k');
            self::fail('expected the timeout');
        } catch (\GuzzleHttp\Exception\ResponseTimeoutException) {
            self::assertSame(1, $mock->count(), 'the second response was not requested');
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('effectfulCalls')]
    public function testEffectfulCallsAreNeverRetriedAfterATimeout(string $method, string $path): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $request = new \GuzzleHttp\Psr7\Request($method, $path);
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\NetworkTimeoutException('read timed out', $request),
            new Response(200),
        ]);
        $client->getConfig('handler')->setHandler($mock);

        try {
            $client->request($method, $path);
            self::fail('expected the timeout');
        } catch (\GuzzleHttp\Exception\NetworkTimeoutException) {
            self::assertSame(1, $mock->count(), 'the second response was not requested');
        }
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function headerAndBasicAuthInvocations(): iterable
    {
        yield 'dapr-app-id header' => ['GET', '/charge', ['headers' => ['dapr-app-id' => 'orders']]];
        yield 'Dapr-App-Id mixed-case header' => ['PUT', '/charge', ['headers' => ['Dapr-App-Id' => 'orders']]];
        yield 'Basic Auth Authorization header with dapr-app-id' => [
            'GET',
            '/charge',
            ['headers' => ['Authorization' => 'Basic ' . base64_encode('dapr-app-id:orders')]],
        ];
        yield 'Basic Auth via Guzzle auth option with dapr-app-id' => [
            'PUT',
            '/charge',
            ['auth' => ['dapr-app-id', 'orders']],
        ];
        yield 'Basic Auth dapr-app-id username in URL' => [
            'GET',
            'http://dapr-app-id:orders@localhost:3500/charge',
            [],
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('headerAndBasicAuthInvocations')]
    public function testHeaderAndBasicAuthInvocationsAreNeverRetriedAfterAReadTimeout(
        string $method,
        string $uri,
        array $options,
    ): void {
        $client = DaprHttpClient::sidecar(retries: 2);
        $request = new \GuzzleHttp\Psr7\Request($method, $uri);
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\NetworkTimeoutException('read timed out', $request),
            new Response(200),
        ]);
        $client->getConfig('handler')->setHandler($mock);

        try {
            $client->request($method, $uri, $options);
            self::fail('expected the read timeout');
        } catch (\GuzzleHttp\Exception\NetworkTimeoutException) {
            self::assertSame(1, $mock->count(), 'the second response was not requested');
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function proxyBasicAuthMetadataGets(): iterable
    {
        yield 'Authorization header' => [
            '/v1.0/metadata',
            ['headers' => ['Authorization' => 'Basic ' . base64_encode('proxy-user:secret')]],
        ];
        yield 'Guzzle auth option' => ['/v1.0/metadata', ['auth' => ['proxy-user', 'secret']]];
        yield 'URL userinfo' => ['http://proxy-user:secret@localhost:3500/v1.0/metadata', []];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('proxyBasicAuthMetadataGets')]
    public function testPlainMetadataGetWithProxyBasicAuthStillRetries(string $uri, array $options): void
    {
        $client = DaprHttpClient::sidecar(retries: 2);
        $request = new \GuzzleHttp\Psr7\Request('GET', $uri);
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\NetworkTimeoutException('read timed out', $request),
            new Response(200, body: '{"id":"app"}'),
        ]);
        $client->getConfig('handler')->setHandler($mock);

        self::assertSame('{"id":"app"}', (string) $client->get($uri, $options)->getBody());
        self::assertSame(0, $mock->count());
    }

    /** @return iterable<string, array{string}> */
    public static function perCallTokenHeaderNames(): iterable
    {
        yield 'canonical case' => ['Dapr-Api-Token'];
        yield 'lower case' => ['dapr-api-token'];
        yield 'upper case' => ['DAPR-API-TOKEN'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('perCallTokenHeaderNames')]
    public function testPerCallTokenHeaderCannotReplaceTheConfiguredToken(string $headerName): void
    {
        putenv('DAPR_API_TOKEN=configured-token');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(204)]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $transport = new \Dapr\Client\Transport\GuzzleTransport(DaprHttpClient::create(['handler' => $stack]));

        new \Dapr\Client\Handlers\InvokeHandler($transport)->invoke('target-app', 'do-thing', headers: [
            $headerName => 'caller-token',
        ]);

        self::assertSame(['configured-token'], $history[0]['request']->getHeader('dapr-api-token'));
    }
}
