<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Internal\Transport;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Internal\CallPolicy;
use Dapr\Client\Internal\CurlRequest;
use Dapr\Client\Internal\HeaderFields;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Tests\Mocks\CleanDaprEnvironment;
use Dapr\Tests\Mocks\FixtureServer;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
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
        yield 'HTTP/1.0' => ['http10', 200, 'old', ['Connection' => ['close']]];
        yield 'no reason' => ['no-reason', 200, 'hi', ['Content-Length' => ['2']]];
        yield 'compressed unasked' => ['gzip', 200, '{"packed":true}', [
            'x-encoded-content-encoding' => ['gzip'],
            'x-encoded-content-length' => ['35'],
        ]];
        yield 'chunked' => ['chunked', 200, 'abcde', ['Transfer-Encoding' => ['chunked']]];
        yield 'trailer' => ['trailer', 200, 'abc', ['Transfer-Encoding' => ['chunked'], 'Trailer' => ['X-T']]];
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
            self::assertSame($headers, $answer->getHeaders());
            self::assertSame($body, $answer->getBody()->getContents());
            self::assertTrue($answer->getBody()->eof());
        }
    }

    /** @return iterable<string, array{0: string, 1: class-string<DaprException>, 2: string, 3?: ?int, 4?: ?string}> */
    public static function failures(): iterable
    {
        yield 'Dapr error' => ['refused', DaprException::class, 'ERR_STORE: not found: s', 400, 'ERR_STORE'];
        yield 'other error' => ['broken', DaprException::class, 'oops', 500];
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
        foreach ([false, true] as $stream) {
            $failure = $this->failure(['stream' => $stream], "/v1.0/{$name}");

            self::assertSame($class, $failure::class);
            self::assertStringContainsString($message, $failure->getMessage());
            self::assertSame([$status, $code], [$failure->getStatusCode(), $failure->getDaprErrorCode()]);
        }
    }

    #[DataProvider('brokenBodies')]
    public function testAnAnswerThatBreaksOffIsNotSidecarUnavailable(string $name): void
    {
        $failure = $this->failure([], "/v1.0/{$name}");
        self::assertSame(DaprException::class, $failure::class, 'The sidecar may have served the call');
        self::assertSame(200, $failure->getStatusCode());

        $body = $this->transport()->request('GET', "/v1.0/{$name}", ['stream' => true])->wait()->getBody();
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

    /**
     * cURL repeats a request on its own when a kept connection closes without an answer. The sidecar that has read it is
     * gone, so the repeat is refused, which looks like a request that was never sent.
     */
    public function testARequestLostOnAKeptConnectionIsNotReportedAsNeverSent(): void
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
        $transport = new CurlTransport(new SidecarConfig('http://' . trim((string) fgets($pipes[1]))), 5.0);

        $transport->request('DELETE', '/v1.0/state/s/first')->wait();
        $lost = $this->failure([], '/v1.0/state/s/second', $transport, 'DELETE');
        fclose($pipes[1]);
        proc_close($server);

        self::assertSame(SidecarUnavailable::class, $lost::class, $lost->getMessage());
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

    public function testAStreamedAnswerMayTakeLongerThanTheTimeoutWhileItProceeds(): void
    {
        $body = $this->transport()->request('GET', '/v1.0/trickle', ['stream' => true])->wait()->getBody();

        self::assertSame('ab', $body->read(100), 'What has arrived is not held back');
        self::assertSame('ababab', $body->getContents());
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
        yield 'query string' => ['GET', '/x', ['query' => 'key=a&key=b%20c'], '/x?key=a&key=b%20c', $defaults, ''];
        yield 'body' => ['POST', '/x', ['body' => "[\0\r\n]"], '/x', [...$defaults, 'content-length: 5'], "[\0\r\n]"];
        yield 'patch' => ['PATCH', '/x', ['body' => '1'], '/x', [...$defaults, 'content-length: 1'], '1'];
        yield 'empty post' => ['POST', '/x', ['body' => ''], '/x', [...$defaults, 'content-length: 0'], ''];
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

    public function testABodyThatCannotBeReadFailsItsCallOnly(): void
    {
        $transport = $this->transport();
        $body = FnStream::decorate(Utils::streamFor('abc'), [
            'read' => static fn(): never => throw new \RuntimeException('disk gone'),
        ]);
        $broken = $transport->request('POST', '/x', ['body' => $body]);
        $ok = $transport->request('GET', '/v1.0/ok');

        self::assertSame(200, $ok->wait()->getStatusCode());
        $this->expectException(SidecarUnavailable::class);
        $this->expectExceptionMessage('disk gone');
        $broken->wait();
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

    /** @return iterable<string, array{string, string, bool, 3?: int, 4?: array<string, string>, 5?: string|StreamInterface}> */
    public static function repeats(): iterable
    {
        yield 'read' => ['GET', '/v1.0/state/s/k', true];
        yield 'read, no answer' => ['GET', '/v1.0/state/s/k', true, 0];
        yield 'read, broken answer' => ['GET', '/v1.0/state/s/k', false, 200];
        yield 'read, other error' => ['GET', '/v1.0/state/s/k', false, 500];
        yield 'write' => ['PUT', '/v1.0/x', true, 503, [], 'body'];
        yield 'write of a stream' => ['PUT', '/v1.0/x', true, 503, [], Utils::streamFor('body')];
        yield 'write of a stream that has gone' => ['PUT', '/v1.0/x', false, 503, [], new NoSeekStream(Utils::streamFor('b'))];
        yield 'publish' => ['POST', '/v1.0/publish/p/t', false];
        yield 'delete' => ['DELETE', '/v1.0/state/s/k', true, 0];
        yield 'conditional delete' => ['DELETE', '/v1.0/state/s/k', true, 503, ['If-Match' => 'e']];
        yield 'conditional delete, no answer' => ['DELETE', '/v1.0/state/s/k', false, 0, ['If-Match' => 'e']];
        yield 'configuration' => ['GET', '/v1.0/configuration/config', true];
        // Registration creates a sidecar subscription; a lost response would orphan one the caller cannot remove.
        yield 'configuration subscription' => ['GET', '/v1.0/configuration/config/subscribe', false];
        yield 'alpha configuration subscription' => ['GET', '/v1.0-alpha1/configuration/config/subscribe', false];
        // Retrying unsubscribe after a lost 200 returns "does not exist", masking whether the first request succeeded.
        yield 'configuration unsubscribe' => ['GET', '/v1.0/configuration/config/sub-1/unsubscribe', false];
        yield 'service invocation' => ['PUT', '/v1.0/invoke/orders/method/charge', false];
        yield 'invocation, no answer' => ['PUT', '/v1.0/invoke/orders/method/charge', false, 0];
        yield 'invocation behind a dot segment' => ['PUT', '/v1.0/state/../invoke/orders/method/charge', false];
        yield 'invocation behind an encoded one' => ['PUT', '/v1.0/state/%2E%2E/invoke/orders/method/charge', false];
        yield 'invocation behind a doubled slash' => ['PUT', '/v1.0//invoke/orders/method/charge', false];
        yield 'invocation by header' => ['GET', '/charge', false, 503, ['dapr-app-id' => 'orders']];
        yield 'invocation by Basic Auth' => ['GET', '/charge', false, 503, [
            'Authorization' => 'Basic ' . base64_encode('dapr-app-id:orders'),
        ]];
        yield 'binding' => ['PUT', '/v1.0/bindings/orders', false];
        yield 'actor' => ['GET', '/v1.0/actors/Cart/one/method/charge', false];
    }

    /**
     * @param int $status of the answer, `0` for none and `200` for one that has broken off
     * @param array<string, string> $headers
     */
    #[DataProvider('repeats')]
    public function testOnlyCallsThatAreSafeToRepeatAreRepeated(
        string $method,
        string $path,
        bool $repeated,
        int $status = 503,
        array $headers = [],
        string|StreamInterface $body = '',
    ): void {
        $request = new CurlRequest($method, "http://h/prefix{$path}", $path, new HeaderFields($headers), $body, 0, 0, false);
        $outcome = match ($status) {
            0 => new SidecarUnavailable('lost'),
            200 => new DaprException('broken off', statusCode: 200),
            default => new Response($status),
        };
        $policy = new CallPolicy(2, null);

        self::assertSame($repeated ? 100 : null, $policy->backoff($request, 1, $outcome));
        self::assertSame($repeated ? 200 : null, $policy->backoff($request, 2, $outcome));
        self::assertNull($policy->backoff($request, 3, $outcome));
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
    }

    public function testALoggerThatThrowsFailsItsOwnCallOnly(): void
    {
        $transport = $this->transport(log: $this->log('/v1.0/empty'));
        $ok = $transport->request('GET', '/v1.0/ok');
        $unlogged = $transport->request('GET', '/v1.0/empty');

        self::assertSame(200, $ok->wait()->getStatusCode());
        $this->expectExceptionMessage('disk full');
        $unlogged->wait();
    }

    public function testACallCancelledDuringItsBackoffIsNotSentAgain(): void
    {
        $transport = $this->transport(retries: 1);
        $path = '/v1.0/' . uniqid() . '/busy-then-ok';

        [$status, $state] = Concurrent::all(
            static fn(): int => Await::response($transport, 'GET', '/v1.0/ok')->getStatusCode(),
            static function () use ($transport, $path): string {
                $call = $transport->request('GET', $path);
                Concurrent::delay(0.05);
                $call->cancel();
                Concurrent::delay(0.1);

                return $call->getState();
            },
        );

        self::assertSame([200, 'rejected'], [$status, $state]);
    }

    public function testACallInFlightCanBeCancelled(): void
    {
        $call = $this->transport()->request('GET', '/v1.0/slow-head');
        Scheduler::get()->pump();
        $call->cancel();

        self::assertSame('rejected', $call->getState());
    }

    public function testAnAnswerKeepsNoMemoryAfterItsCall(): void
    {
        $state = new StateHandler($this->transport());
        $state->get('s', 'ok');
        gc_collect_cycles();
        gc_disable();
        $before = memory_get_usage();
        for ($i = 0; $i < 100; ++$i) {
            $state->get('s', 'ok');
            $this->transport()->request('GET', '/v1.0/ok', ['stream' => true])->wait()->getBody()->read(2);
        }
        $after = memory_get_usage();
        gc_enable();

        self::assertLessThan(20_000, $after - $before, 'A call leaves a reference cycle behind');
    }

    private function transport(
        ?string $token = null,
        int $retries = 0,
        ?AbstractLogger $log = null,
    ): CurlTransport {
        $sidecar = new SidecarConfig('http://127.0.0.1:' . self::$server?->port, $token);

        return new CurlTransport($sidecar, timeout: 0.4, logger: $log, retries: $retries);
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
