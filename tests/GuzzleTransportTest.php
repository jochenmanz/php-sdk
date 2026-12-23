<?php

declare(strict_types=1);

use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DaprThrowable;
use Dapr\Exceptions\SidecarUnavailable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class GuzzleTransportTest extends TestCase
{
    /** @var list<array{request: \Psr\Http\Message\RequestInterface, options: array<string, mixed>}> */
    private array $history = [];

    private function transport(Response|\Throwable ...$responses): GuzzleTransport
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new GuzzleTransport(new Client(['handler' => $stack]));
    }

    public function testSendsTheCallInDaprTerms(): void
    {
        $response = $this->transport(new Response(200, [], '"ok"'))->request('POST', '/v1.0/state/store', [
            'body' => '[]',
            'query' => ['metadata.ttl' => '10'],
            'headers' => ['If-Match' => 'e1'],
        ])->wait();

        self::assertSame('"ok"', (string) $response->getBody());
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1.0/state/store', $request->getUri()->getPath());
        self::assertSame('metadata.ttl=10', $request->getUri()->getQuery());
        self::assertSame('e1', $request->getHeaderLine('If-Match'));
        self::assertSame('[]', (string) $request->getBody());
    }

    public function testAStreamIsNeverCutByTheClientTimeout(): void
    {
        $this->transport(new Response(200))->request('GET', '/v1.0/configuration/c/subscribe', ['stream' => true, 'unbounded' => true])->wait();

        self::assertTrue($this->history[0]['options']['stream']);
        self::assertSame(0, $this->history[0]['options']['timeout']);
    }

    public function testAnErrorStatusBecomesADaprExceptionWithTheSidecarsErrorCode(): void
    {
        $transport = $this->transport(new Response(
            400,
            [],
            '{"errorCode":"ERR_STATE_STORE_NOT_FOUND","message":"state store missing is not found"}',
        ));

        try {
            $transport->request('GET', '/v1.0/state/missing/key')->wait();
            self::fail('Expected DaprException');
        } catch (DaprException $e) {
            self::assertSame('ERR_STATE_STORE_NOT_FOUND', $e->getDaprErrorCode());
            self::assertSame(400, $e->getStatusCode());
            self::assertSame('ERR_STATE_STORE_NOT_FOUND: state store missing is not found', $e->getMessage());
            self::assertSame(
                '{"errorCode":"ERR_STATE_STORE_NOT_FOUND","message":"state store missing is not found"}',
                $e->getResponseBody(),
            );
        }
    }

    public function testABodyThatIsNoDaprErrorBecomesTheMessage(): void
    {
        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('{"error":"Internal Server Error"}');
        $this->transport(new Response(500, [], '{"error":"Internal Server Error"}'))->request('GET', '/test')->wait();
    }

    public function testNoResponseBecomesSidecarUnavailable(): void
    {
        $failure = new ConnectException('Connection refused', new Request('GET', '/v1.0/healthz'));

        try {
            $this->transport($failure)->request('GET', '/v1.0/healthz')->wait();
            self::fail('Expected SidecarUnavailable');
        } catch (SidecarUnavailable $e) {
            self::assertNull($e->getStatusCode());
            self::assertNull($e->getDaprErrorCode());
            self::assertNull($e->getResponseBody());
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testARefusedConnectionSaysTheRequestWasNeverSent(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $seen = 0;
        $client = \Dapr\Client\DaprHttpClient::create([
            'base_uri' => "http://127.0.0.1:{$port}",
            'on_stats' => static function () use (&$seen): void {
                $seen++;
            },
        ]);

        try {
            new GuzzleTransport($client)->request('GET', '/v1.0/state/s/k')->wait();
            self::fail('Expected ConnectionFailed');
        } catch (\Dapr\Exceptions\ConnectionFailed) {
            self::assertSame(1, $seen, 'Client on_stats callback should still run');
        }
    }

    /**
     * cURL transparently retries a request when a reused connection closes without a response. The sidecar that read it is
     * gone, so the repeat is refused, which looks like a request that was never sent.
     */
    public function testARequestLostOnAReusedConnectionIsNotReportedAsNeverSent(): void
    {
        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            $connection = stream_socket_accept($server);
            fread($connection, 8192);
            fwrite($connection, "HTTP/1.1 204 No Content\r\nConnection: keep-alive\r\n\r\n");
            fread($connection, 8192);
            PHP;
        $server = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($server);
        $transport = new GuzzleTransport(\Dapr\Client\DaprHttpClient::create([
            'base_uri' => 'http://' . trim((string) fgets($pipes[1])),
            'timeout' => 5.0,
        ]));

        try {
            $transport->request('DELETE', '/v1.0/state/s/first')->wait();
            $transport->request('DELETE', '/v1.0/state/s/second')->wait();
            self::fail('Expected SidecarUnavailable');
        } catch (SidecarUnavailable $lost) {
            self::assertNotInstanceOf(\Dapr\Exceptions\ConnectionFailed::class, $lost, $lost->getMessage());
        } finally {
            fclose($pipes[1]);
            proc_close($server);
        }
    }

    public function testWithoutTransferStatsAFailedConnectionStaysUnknown(): void
    {
        $failure = new ConnectException('refused', new Request('POST', '/v1.0/publish/p/t'));

        try {
            $this->transport($failure)->request('POST', '/v1.0/publish/p/t')->wait();
            self::fail('Expected SidecarUnavailable');
        } catch (SidecarUnavailable $unknown) {
            self::assertNotInstanceOf(\Dapr\Exceptions\ConnectionFailed::class, $unknown);
        }
    }

    public function testAnAnswerWhoseBodyTimedOutIsNotSidecarUnavailable(): void
    {
        $request = new Request('POST', '/v1.0/state/store');
        $failure = new \GuzzleHttp\Exception\ResponseTimeoutException('timed out reading the body', $request, new Response(200));

        try {
            $this->transport($failure)->request('POST', '/v1.0/state/store')->wait();
            self::fail('Expected DaprException');
        } catch (\Dapr\Exceptions\DaprException $e) {
            self::assertNotInstanceOf(
                SidecarUnavailable::class,
                $e,
                'Sidecar responded and may have processed the request',
            );
            self::assertSame(200, $e->getStatusCode());
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testOtherFailuresPassThrough(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('generic error');
        $this->transport(new \RuntimeException('generic error'))->request('GET', '/x')->wait();
    }

    public function testAConstructedExceptionHasNoErrorCode(): void
    {
        $e = new DaprException('plain');

        self::assertNull($e->getDaprErrorCode());
        self::assertNull($e->getStatusCode());
    }

    public function testEveryDeliberateSdkExceptionIsADaprThrowable(): void
    {
        foreach ([
            new DaprException(),
            new \Dapr\Exceptions\SaveStateFailure(),
            new \Dapr\Exceptions\DeleteStateFailure(),
            new \Dapr\Exceptions\StaleObjectEtags('X'),
            new \Dapr\Exceptions\ObjectCreationFailed(),
            new \Dapr\Exceptions\IllegalStateTransition(),
            new \Dapr\Exceptions\Http\NotFound(),
            new \Dapr\Exceptions\KeyNotFound(),
            new \Dapr\Exceptions\WaitTimedOut(),
            new \Dapr\Exceptions\MalformedResponse(),
            new \Dapr\Exceptions\CacheFailure(),
        ] as $exception) {
            self::assertInstanceOf(DaprThrowable::class, $exception, $exception::class);
        }
    }

    public function testEverySdkExceptionClassIsADaprThrowable(): void
    {
        $internal = [\Dapr\AppCallback\CallbackFailed::class];
        $source = realpath(__DIR__ . '/../src');
        self::assertIsString($source);
        $missing = [];
        $checked = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($source) + 1, -strlen('.php'));
            $class = 'Dapr\\' . str_replace('/', '\\', $relative);
            if (!class_exists($class) || !is_subclass_of($class, \Throwable::class)) {
                continue;
            }
            $checked++;
            if (!is_subclass_of($class, DaprThrowable::class) && !in_array($class, $internal, true)) {
                $missing[] = $class;
            }
        }

        self::assertGreaterThan(10, $checked);
        self::assertSame([], $missing, 'Every SDK exception implements DaprThrowable');
    }

    public function testNoBareRuntimeExceptionOrTypeErrorIsThrownOutsideTheAllowList(): void
    {
        // Files that raise PHP's own exception on purpose: the caller broke a contract (a wrong option, class or
        // configuration value) or hosts the SDK wrongly. Sidecar payloads and runtime failures throw a DaprThrowable.
        $allowed = [
            'AppCallback/SapiEmitter.php' => 'emitting after output started is a hosting mistake',
            'Bridge/Laravel/DaprServiceProvider.php' => 'config values, like the sibling InvalidArgumentException errors',
            'Bridge/Symfony/Messenger/DaprPubSubTransportFactory.php' => 'transport options',
            'Client/Internal/TokenRequestOptions.php' => 'the caller\'s own Guzzle options',
            'Helpers/Hydrator.php' => 'a class the caller named cannot be hydrated',
        ];
        $source = realpath(__DIR__ . '/../src');
        self::assertIsString($source);
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($source) + 1);
            $code = (string) file_get_contents($file->getPathname());
            if (
                !array_key_exists($relative, $allowed)
                && preg_match_all('/throw\s+new\s+\\\\?(?:RuntimeException|TypeError)\b/', $code, $matches) > 0
            ) {
                $offenders[$relative] = $matches[0];
            }
        }

        self::assertSame([], $offenders, 'Throw a DaprThrowable, or add the file to the allow-list with a reason.');
        foreach (array_keys($allowed) as $relative) {
            self::assertFileExists($source . '/' . $relative, 'A stale allow-list entry hides nothing.');
        }
    }

    public function testAStreamedCallKeepsItsTimeLimit(): void
    {
        $this->transport(new Response(200))->request('PUT', '/v1.0-alpha1/crypto/v/encrypt', ['stream' => true])->wait();

        self::assertArrayNotHasKey('timeout', $this->history[0]['options']);
    }

    public function testAnUnfollowedRedirectIsRejectedUnlessTheStatusIsTheCalledAppsOwn(): void
    {
        // The client DaprHttpClient builds never follows redirects. A default Guzzle client would follow this one and
        // fail for another reason, so the test would pass without the transport's own check.
        $unfollowing = static fn(Response $response): GuzzleTransport => new GuzzleTransport(new Client([
            'handler' => HandlerStack::create(new MockHandler([$response])),
            'allow_redirects' => false,
        ]));

        try {
            $unfollowing(new Response(302, ['Location' => '/elsewhere']))
                ->request('POST', '/v1.0/publish/pubsub/orders')
                ->wait();
            self::fail('A redirect does not confirm a publish.');
        } catch (DaprException $failure) {
            self::assertSame(302, $failure->getStatusCode());
        }

        $forwarded = $unfollowing(new Response(304))
            ->request('GET', '/v1.0/invoke/app/method/etag', ['forwarded' => true])
            ->wait();

        self::assertSame(304, $forwarded->getStatusCode());
    }

    public function testErrorStatusesAreRejectedEvenWhenTheClientDoesNotThrowOnThem(): void
    {
        $client = new Client([
            'http_errors' => false,
            'handler' => HandlerStack::create(new MockHandler([
                new Response(409, [], '{"errorCode":"ERR_STATE_SAVE","message":"etag mismatch"}'),
                new Response(500),
            ])),
        ]);
        $state = new \Dapr\Client\Handlers\StateHandler(new GuzzleTransport($client));

        try {
            $state->save('store', new \Dapr\State\StateItem('k', 'v', etag: 'old'));
            self::fail('ETag conflict must not succeed');
        } catch (\Dapr\Exceptions\EtagConflict) {
        }
        $this->expectException(DaprException::class);
        $state->save('store', new \Dapr\State\StateItem('k', 'v'));
    }
}
