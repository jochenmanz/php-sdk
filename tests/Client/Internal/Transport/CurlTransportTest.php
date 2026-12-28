<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Internal\Transport;

use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\CleanDaprEnvironment;
use Dapr\Tests\Mocks\FixtureServer;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\AbstractLogger;

final class CurlTransportTest extends TestCase
{
    use CleanDaprEnvironment;

    private static ?FixtureServer $server = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$server = FixtureServer::start(__DIR__ . '/raw-answers-server.py');
        if (self::$server === null) {
            self::markTestSkipped('python3 is needed for the fixture server');
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->inFlight());
    }

    /** @return iterable<string, array{string, int, string, array<string, list<string>>}> */
    public static function answers(): iterable
    {
        yield 'json' => ['ok', 200, '{"a":1}', [
            'Content-Type' => ['application/json'],
            'Etag' => ['"1"'],
            'X-Two' => ['a', 'b'],
            'X-Empty' => [''],
            'Content-Length' => ['7'],
        ]];
        yield 'no content' => ['empty', 204, '', []];
        yield 'HTTP/1.0' => ['http10', 200, 'old', []];
        yield 'compressed unasked' => ['gzip', 200, '{"packed":true}', [
            'x-encoded-content-encoding' => ['gzip'],
            'x-encoded-content-length' => ['35'],
        ]];
        yield 'chunked with a trailer' => ['trailer', 200, 'abc', ['Transfer-Encoding' => ['chunked'], 'Trailer' => ['X-T']]];
        yield 'after an informational one' => ['informed', 200, 'ok', ['Content-Length' => ['2']]];
        yield 'folded header' => ['folded', 200, 'ok', ['X-Long' => ['a b'], 'Content-Length' => ['2']]];
    }

    /**
     * @param array<string, list<string>> $headers
     */
    #[DataProvider('answers')]
    public function testAnAnswerIsReadWholeOrPieceByPiece(string $name, int $status, string $body, array $headers): void
    {
        foreach ([false, true] as $stream) {
            $answer = $this->transport()->request('GET', "/v1.0/{$name}", ['stream' => $stream])->wait();

            self::assertSame($status, $answer->getStatusCode());
            self::assertSame(['close'], $answer->getHeader('Connection'));
            self::assertSame($headers, $answer->withoutHeader('Connection')->getHeaders());
            self::assertSame($body, $answer->getBody()->getContents());
            self::assertTrue($answer->getBody()->eof());
        }
    }

    /** @return iterable<string, array{0: string, 1: class-string<DaprException>, 2: string, 3?: ?int, 4?: ?string}> */
    public static function failures(): iterable
    {
        yield 'Dapr error' => ['refused', DaprException::class, 'ERR_STORE: not found: s', 400, 'ERR_STORE'];
        yield 'error without a body' => ['busy', DaprException::class, 'Dapr sidecar answered HTTP 503', 503];
        yield 'redirect' => ['moved', DaprException::class, 'Dapr sidecar answered HTTP 302', 302];
        yield 'impossible status' => ['bad-status', SidecarUnavailable::class, 'other than an HTTP response'];
        yield 'not HTTP' => ['no-http', SidecarUnavailable::class, 'cURL error'];
        yield 'nothing' => ['silent', SidecarUnavailable::class, 'could not be reached'];
        yield 'half of the headers' => ['half-head', SidecarUnavailable::class, 'closed before the answer was complete'];
        yield 'timeout in the headers' => ['slow-head', SidecarUnavailable::class, 'timed out'];
    }

    /**
     * @param class-string<DaprException> $class
     */
    #[DataProvider('failures')]
    public function testAFailureIsADaprException(
        string $name,
        string $class,
        string $message,
        ?int $status = null,
        ?string $code = null,
    ): void {
        $transport = $this->transport(timeout: $name === 'slow-head' ? 0.1 : 5.0);
        foreach ([false, true] as $stream) {
            $failure = $this->failure(['stream' => $stream], "/v1.0/{$name}", $transport);

            self::assertSame($class, $failure::class);
            self::assertStringContainsString($message, $failure->getMessage());
            self::assertSame([$status, $code], [$failure->getStatusCode(), $failure->getDaprErrorCode()]);
        }
    }

    #[DataProvider('brokenBodies')]
    public function testAnAnswerThatBreaksOffIsNotSidecarUnavailable(string $name): void
    {
        $transport = $this->transport(timeout: $name === 'slow-body' ? 0.25 : 5.0);
        $failure = $this->failure([], "/v1.0/{$name}", $transport);
        self::assertSame(DaprException::class, $failure::class, 'The sidecar may have served the call');
        self::assertSame(200, $failure->getStatusCode());

        $body = $transport->request('GET', "/v1.0/{$name}", ['stream' => true])->wait()->getBody();
        self::assertSame('abc', $body->read(100));
        $this->expectException(DaprException::class);
        $body->read(100);
    }

    /** @return iterable<array{string}> */
    public static function brokenBodies(): iterable
    {
        yield 'connection closed' => ['half-body'];
        yield 'timeout' => ['slow-body'];
    }

    public function testARedirectOfAnInvokedAppIsItsAnswer(): void
    {
        foreach (['moved' => 302, 'unmodified' => 304] as $name => $status) {
            $answer = $this->transport()->request('GET', "/v1.0/{$name}", ['forwarded' => true])->wait();
            self::assertSame($status, $answer->getStatusCode());
        }
    }

    public function testARefusedConnectionSaysThatNothingWasSent(): void
    {
        $transport = new CurlTransport(new SidecarConfig('http://127.0.0.1:1'), retries: 1);
        foreach ([false, true] as $stream) {
            $failure = $this->failure(['stream' => $stream], '/v1.0/state/s/k', $transport);

            self::assertSame(ConnectionFailed::class, $failure::class);
            self::assertStringContainsString('(cURL error 7, GET /v1.0/state/s/k)', $failure->getMessage());
        }
    }

    public function testTheAnswerOfAProxyIsNotTheOneOfTheSidecar(): void
    {
        putenv('https_proxy=http://127.0.0.1:' . self::$server?->port);
        try {
            $transport = new CurlTransport(new SidecarConfig('https://dapr.example.com'), timeout: 1.0);
            $failure = $this->failure([], '/v1.0/state/s/k', $transport);
        } finally {
            putenv('https_proxy');
        }

        self::assertNull($failure->getStatusCode(), 'The proxy has answered 200');
        self::assertInstanceOf(SidecarUnavailable::class, $failure);
    }

    #[TestWith(['127.0.0.1'])]
    #[TestWith(['localhost'])]
    public function testCallsToThisMachineUseNoProxy(string $host): void
    {
        putenv('http_proxy=http://127.0.0.1:1');
        try {
            $transport = new CurlTransport(new SidecarConfig("http://{$host}:" . self::$server?->port), timeout: 5.0);
            $answer = $transport->request('GET', '/v1.0/ok')->wait();
        } finally {
            putenv('http_proxy');
        }

        self::assertSame(200, $answer->getStatusCode());
    }

    public function testAStreamedAnswerMayTakeLongerThanTheTimeoutWhileItProceeds(): void
    {
        $body = $this->transport(timeout: 0.3)->request('GET', '/v1.0/trickle', ['stream' => true])->wait()->getBody();

        $first = $body->read(100);
        self::assertLessThan(8, strlen($first), 'What has arrived is not held back');
        self::assertSame(strlen($first), $body->tell());
        self::assertFalse($body->eof());
        self::assertSame('abababab', $first . $body->getContents());
        self::assertSame([8, true, ''], [$body->tell(), $body->eof(), $body->read(1)]);
        self::assertSame([true, false, false, null], [$body->isReadable(), $body->isSeekable(), $body->isWritable(), $body->getSize()]);
    }

    public function testAStreamedCallHasTakenTheWholeBodyBeforeItReturns(): void
    {
        $body = Utils::streamFor(str_repeat('x', 1_000_000)); // just too small to ask the sidecar first

        $answer = $this->transport()->request('POST', '/v1.0/early', ['stream' => true, 'body' => $body])->wait();
        $body->close();

        self::assertMatchesRegularExpression('/^[1-9]\d+ more bytes$/', $answer->getBody()->getContents());
    }

    public function testClosingAStreamedAnswerClosesItsConnection(): void
    {
        gc_disable();
        try {
            $body = $this->transport()->request('GET', '/v1.0/abandoned', ['stream' => true])->wait()->getBody();
            self::assertSame('abc', $body->read(3));
            $body->close();
            for ($i = 0; $i < 20 && !($closed ?? false); ++$i) {
                usleep(10_000);
                $closed = $this->transport()->request('GET', "/v1.0/{$i}/was-closed", ['stream' => true]);
                $closed = $closed->then(static fn(): bool => true, static fn(): bool => false)->wait();
            }
        } finally {
            gc_enable();
        }

        self::assertTrue($closed);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, string, list<string>, string}> */
    public static function requests(): iterable
    {
        $defaults = ['accept: application/json', 'content-type: application/json', 'dapr-api-token: secret'];
        yield 'read' => ['GET', '/v1.0/state/s/a%2Fb+c@d', [], '/v1.0/state/s/a%2Fb+c@d', $defaults, ''];
        yield 'query map' => ['GET', '/x', ['query' => ['m.ttl' => '1 ü&', 'n' => 2]], '/x?m.ttl=1%20%C3%BC%26&n=2', $defaults, ''];
        yield 'body' => ['POST', '/x', ['body' => "[\0\r\n]"], '/x', [...$defaults, 'content-length: 5'], "[\0\r\n]"];
        yield 'empty put' => ['PUT', '/x', [], '/x', [...$defaults, 'content-length: 0'], ''];
        yield 'delete' => ['DELETE', '/x', ['headers' => ['If-Match' => '"1"']], '/x', [...$defaults, 'if-match: "1"'], ''];
        yield 'stream' => ['POST', '/x', ['body' => Utils::streamFor('abc')], '/x', [...$defaults, 'content-length: 3'], 'abc'];
        yield 'headers' => [
            'GET',
            '/x',
            ['headers' => [
                'content-type' => 'text/plain',
                'X-A' => ['1', '2'],
                'X-Empty' => '',
                'Dapr-Api-Token' => 'another',
                'Content-Length' => '99',
                'Transfer-Encoding' => 'chunked',
            ]],
            '/x',
            ['accept: application/json', 'content-type: text/plain', 'dapr-api-token: secret', 'x-a: 1', 'x-a: 2', 'x-empty:'],
            '',
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $headers
     */
    #[DataProvider('requests')]
    public function testARequestIsSentAsItIsGiven(
        string $method,
        string $path,
        array $options,
        string $target,
        array $headers,
        string $body,
    ): void {
        $headers = [...$headers, 'host: 127.0.0.1:' . self::$server?->port, 'user-agent: DaprPHPSDK/v2.0'];
        sort($headers);

        self::assertSame(
            ["{$method} {$target} HTTP/1.1", $headers, $body],
            $this->received($this->transport('secret')->request($method, $path, $options)->wait()),
        );
    }

    public function testABodyOfUnknownLengthIsSentInChunks(): void
    {
        $pieces = ['ab', 'c'];
        $body = new PumpStream(static function () use (&$pieces): string|false {
            return array_shift($pieces) ?? false;
        });

        [, $headers, $sent] = $this->received($this->transport()->request('POST', '/x', ['body' => $body])->wait());

        self::assertSame("3\r\nabc\r\n0\r\n\r\n", $sent);
        self::assertContains('transfer-encoding: chunked', $headers);
        self::assertContains('expect: 100-continue', $headers, 'The sidecar may refuse the body first');
    }

    public function testACallThatBreaksInTheAppFailsAlone(): void
    {
        $transport = $this->transport(log: $this->log('/v1.0/empty'));
        $body = FnStream::decorate(Utils::streamFor('abc'), [
            'read' => static fn(): never => throw new \RuntimeException('disk gone'),
        ]);
        $unreadable = $transport->request('POST', '/x', ['body' => $body]);
        $unlogged = $transport->request('GET', '/v1.0/empty');
        $ok = $transport->request('GET', '/v1.0/ok');

        self::assertSame(200, $ok->wait()->getStatusCode());
        foreach ([[$unreadable, 'disk gone'], [$unlogged, 'disk full']] as [$broken, $reason]) {
            try {
                $broken->wait();
                self::fail("The call got through although its {$reason}");
            } catch (\RuntimeException $failure) {
                self::assertStringContainsString($reason, $failure->getMessage());
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2?: string}> */
    public static function impossibleRequests(): iterable
    {
        yield 'unencoded path' => ['/a b', []];
        yield 'other host' => ['http://example.com/x', []];
        yield 'line break in the query' => ['/x', ['query' => "a\r\nb"]];
        yield 'line break in a header' => ['/x', ['headers' => ['X' => "a\r\nY: b"]]];
        yield 'header name' => ['/x', ['headers' => ['X Y' => 'a']]];
        yield 'method' => ['/x', [], "GET /y HTTP/1.1\r\nHost: a\r\n\r\nDELETE"];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('impossibleRequests')]
    public function testARequestThatCouldBecomeAnotherIsNotSent(
        string $path,
        array $options,
        string $method = 'GET',
    ): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->transport()->request($method, $path, $options);
    }

    public function testAnEndpointThatIsNotHttpIsRefused(): void
    {
        $failure = $this->failure([], '/hostname', new CurlTransport(new SidecarConfig('file:///etc')));

        self::assertStringContainsString('disabled', $failure->getMessage());
    }

    public function testAnImpossibleTimeoutIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CurlTransport(new SidecarConfig(), timeout: -1.0);
    }

    /** @return array<string, array{string, string, bool, 3?: string, 4?: array<string, string>, 5?: string|StreamInterface}> */
    private static function repeats(): array
    {
        $state = '/v1.0/state/s/k';
        $charge = '/v1.0/invoke/orders/method/charge';

        return [
            'read' => ['GET', $state, true],
            'read, no answer' => ['GET', $state, true, 'silent-then-ok'],
            'read, broken answer' => ['GET', $state, false, 'half-body-then-ok'],
            'read, other error' => ['GET', $state, false, 'refused-then-ok'],
            'read, busy twice' => ['GET', $state, false, 'busy'],
            'write' => ['PUT', '/v1.0/x', true, 'busy-then-ok', [], 'body'],
            'write of a stream' => ['PUT', '/v1.0/x', true, 'busy-then-ok', [], Utils::streamFor('body')],
            'write of a stream that has gone' => ['PUT', '/v1.0/x', false, 'busy-then-ok', [], new NoSeekStream(Utils::streamFor('b'))],
            'publish' => ['POST', '/v1.0/publish/p/t', false],
            'delete' => ['DELETE', $state, true, 'silent-then-ok'],
            'conditional delete' => ['DELETE', $state, true, 'busy-then-ok', ['If-Match' => 'e']],
            'conditional delete, no answer' => ['DELETE', $state, false, 'silent-then-ok', ['If-Match' => 'e']],
            'configuration' => ['GET', '/v1.0/configuration/config', true],
            // Registration creates a sidecar subscription; a lost response would orphan one the caller cannot remove.
            'configuration subscription' => ['GET', '/v1.0/configuration/config/subscribe', false],
            'alpha configuration subscription' => ['GET', '/v1.0-alpha1/configuration/config/subscribe', false],
            // Retrying unsubscribe after a lost 200 returns "does not exist", masking whether the first request succeeded.
            'configuration unsubscribe' => ['GET', '/v1.0/configuration/config/sub-1/unsubscribe', false],
            'invocation' => ['PUT', $charge, false],
            'invocation, no answer' => ['PUT', $charge, false, 'silent-then-ok'],
            'invocation behind a dot segment' => ['PUT', '/v1.0/state/../invoke/orders/method/charge', false],
            'invocation behind an encoded one' => ['PUT', '/v1.0/state/%2E%2E/invoke/orders/method/charge', false],
            'invocation behind a doubled slash' => ['PUT', '/v1.0//invoke/orders/method/charge', false],
            'invocation by header' => ['GET', '/charge', false, 'busy-then-ok', ['dapr-app-id' => 'orders']],
            'invocation by Basic Auth' => ['GET', '/charge', false, 'busy-then-ok', [
                'Authorization' => 'Basic ' . base64_encode('dapr-app-id:orders'),
            ]],
            'invocation by Basic Auth in another spelling' => ['GET', '/charge', false, 'busy-then-ok', [
                'Authorization' => 'basic  ' . base64_encode('Dapr-App-ID:orders'),
            ]],
            'read through a proxy with its own Basic Auth' => ['GET', $state, true, 'busy-then-ok', [
                'Authorization' => 'Basic ' . base64_encode('user:password'),
            ]],
            'binding' => ['PUT', '/v1.0/bindings/orders', false],
            'actor' => ['GET', '/v1.0/actors/Cart/one/method/charge', false],
        ];
    }

    public function testOnlyCallsThatAreSafeToRepeatAreRepeated(): void
    {
        $transport = $this->transport(retries: 1);
        $calls = [];
        foreach (self::repeats() as $name => $case) {
            [$method, $path, , $answer, $headers, $body] = $case + [3 => 'busy-then-ok', [], ''];
            $calls[$name] = $transport->request($method, $path, [
                'query' => ['answer' => $answer, 'case' => $name],
                'headers' => $headers,
                'body' => $body,
            ]);
        }

        // Only the second answer to a call is a success.
        $repeated = array_map(
            static fn(PromiseInterface $call): bool => $call->then(static fn(): bool => true, static fn(): bool => false)->wait(),
            $calls,
        );

        self::assertSame(array_map(static fn(array $case): bool => $case[2], self::repeats()), $repeated);
    }

    public function testTheAddressOfAnEndpointMayInvokeAnAppToo(): void
    {
        $sidecar = new SidecarConfig('http://Dapr-App-Id%3Aorders@127.0.0.1:' . self::$server?->port . '/');
        $transport = new CurlTransport($sidecar, retries: 1);

        $this->expectException(DaprException::class);
        $transport->request('GET', '/' . uniqid() . '/busy-then-ok')->wait();
    }

    /** The first attempt may have done its work, so the failure of the second one must not say that nothing was sent. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAFailureAfterARetryRemembersTheFirstAttempt(bool $isStreamed): void
    {
        $once = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s); fread($c, 9);';
        $sidecar = proc_open([PHP_BINARY, '-r', $once], [['null'], ['pipe', 'w']], $pipes);
        self::assertIsResource($sidecar);
        $transport = new CurlTransport(new SidecarConfig('http://' . trim((string) fgets($pipes[1]))), retries: 1);
        try {
            $transport->request('GET', '/v1.0/state/s/k', ['stream' => $isStreamed])->wait();
            self::fail('Nobody answers');
        } catch (SidecarUnavailable $failure) {
            self::assertNotInstanceOf(ConnectionFailed::class, $failure);
        } finally {
            proc_close($sidecar);
        }
    }

    public function testARetryWaitsForItsBackoffAndTheLogCoversAllAttempts(): void
    {
        $log = $this->log();
        $transport = $this->transport(retries: 1, log: $log);
        foreach ([false, true] as $stream) {
            $path = '/v1.0/' . uniqid() . '/busy-then-ok';
            $started = hrtime(true);

            $answer = $transport->request('GET', $path, ['stream' => $stream, 'query' => ['secret' => '1']])->wait();

            self::assertSame(200, $answer->getStatusCode());
            self::assertGreaterThan(0.09, (hrtime(true) - $started) / 1e9);
            self::assertSame("GET {$path} 200", array_pop($log->lines));
            self::assertSame([], $log->lines);
        }
        $this->failure([], '/v1.0/silent', $transport, 'POST');
        self::assertSame(['POST /v1.0/silent ' . SidecarUnavailable::class], $log->lines);

        $started = hrtime(true);
        $this->failure([], '/v1.0/busy', $this->transport(retries: 2), 'GET');
        self::assertGreaterThan(0.29, (hrtime(true) - $started) / 1e9, 'The second pause is twice as long');
    }

    public function testACallCanBeCancelledInFlightAndInABackoff(): void
    {
        $transport = $this->transport(retries: 1);

        $states = Concurrent::all(...array_map(static fn(string $path): \Closure => static function () use ($transport, $path): string {
            $call = $transport->request('GET', $path);
            Concurrent::delay(0.03);
            $call->cancel();

            return $call->getState();
        }, ['/v1.0/slow-head', '/v1.0/busy']));

        self::assertSame(['rejected', 'rejected'], $states);
        self::assertSame(0, Scheduler::get()->inFlight());
        self::assertSame(200, $transport->request('GET', '/v1.0/late')->wait()->getStatusCode(), 'The backoff ends during this call');
    }

    public function testCallsOfAGroupGoOnTogetherAndEndWithTheFirstFailure(): void
    {
        $state = new StateHandler($this->transport());
        $late = static fn(): mixed => $state->get('s', 'late')->value;
        $began = hrtime(true);

        self::assertSame(array_fill(0, 5, true), Concurrent::all($late, $late, $late, $late, $late));
        self::assertLessThan(5 * 0.15, (hrtime(true) - $began) / 1e9, 'The calls went one after another');

        $timingOut = new StateHandler($this->transport(timeout: 0.05));
        $cancelled = 0;
        $sibling = static function () use ($state, &$cancelled): void {
            try {
                $state->get('s', 'slow-head');
            } catch (TaskCancelled $thrown) {
                ++$cancelled;

                throw $thrown;
            }
        };
        try {
            Concurrent::all(static fn() => $timingOut->get('s', 'slow-head'), $sibling, $sibling);
            self::fail('Expected the timeout to fail the group');
        } catch (SidecarUnavailable) {
        }
        self::assertSame(2, $cancelled);
    }

    /**
     * cURL reads the stream of a caller while the scheduler polls. Two tasks that send the same stream must take turns, or
     * each request would get parts of it.
     */
    public function testAStreamThatTwoTasksSendArrivesWholeTwice(): void
    {
        $dapr = DaprClient::over($this->transport());
        $bytes = random_bytes(1_000_000);
        $body = Utils::streamFor($bytes);
        $invoke = static fn(): ResponseInterface => $dapr->invoke->invokeMethod('app', 'upload', $body, contentType: 'application/octet-stream');
        $store = static fn() => $dapr->binaryStore->set('s', 'file', $body);

        foreach (Concurrent::all($invoke, $invoke) as $echo) {
            self::assertSame(sha1($bytes), sha1($this->received($echo)[2]));
        }
        Concurrent::all($store, $store);
    }

    public function testAnAnswerKeepsNoMemoryAfterItsCall(): void
    {
        $state = new StateHandler($this->transport());
        $calls = function (int $rounds) use ($state): void {
            for ($i = 0; $i < $rounds; ++$i) {
                $state->get('s', 'ok');
                $this->transport()->request('GET', '/v1.0/ok', ['stream' => true])->wait()->getBody()->read(2);
            }
        };
        $calls(5); // loads the classes and fills the buffers that stay
        gc_collect_cycles();
        gc_disable();
        $before = memory_get_usage();
        $calls(30);
        $after = memory_get_usage();
        gc_enable();

        self::assertLessThan(6_000, $after - $before, 'A call leaves a reference cycle behind');
    }

    private function transport(
        ?string $token = null,
        int $retries = 0,
        ?AbstractLogger $log = null,
        float $timeout = 5.0,
    ): CurlTransport {
        $sidecar = new SidecarConfig('http://127.0.0.1:' . self::$server?->port . '/', $token);

        return new CurlTransport($sidecar, timeout: $timeout, logger: $log, retries: $retries);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function failure(
        array $options,
        string $path,
        ?CurlTransport $transport = null,
        string $method = 'GET',
    ): DaprException {
        try {
            ($transport ?? $this->transport())->request($method, $path, $options)->wait();
        } catch (DaprException $failure) {
            return $failure;
        }
        self::fail('The call should have failed');
    }

    private function log(?string $brokenFor = null): AbstractLogger
    {
        return new class($brokenFor) extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function __construct(
                private readonly ?string $brokenFor,
            ) {}

            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($context['uri'] === $this->brokenFor) {
                    throw new \RuntimeException('disk full');
                }
                $this->lines[] = "{$context['method']} {$context['uri']} " . ($context['status'] ?? $context['error']);
            }
        };
    }

    /**
     * @return array{string, list<string>, string} request line, sorted headers with lowercase names, and body
     */
    private function received(ResponseInterface $echo): array
    {
        [$head, $body] = explode("\r\n\r\n", (string) base64_decode((string) $echo->getBody(), true), 2);
        $lines = explode("\r\n", $head);
        $first = (string) array_shift($lines);
        $headers = array_map(static function (string $line): string {
            [$name, $value] = explode(':', $line, 2);

            return strtolower($name) . ':' . $value;
        }, $lines);
        sort($headers);

        return [$first, $headers, $body];
    }
}
