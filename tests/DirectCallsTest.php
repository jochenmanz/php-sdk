<?php

declare(strict_types=1);

use Dapr\Client\DaprHttpClient;
use Dapr\Client\Internal\DirectCalls;
use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DaprThrowable;
use Dapr\Mocks\CleanDaprEnvironment;
use Dapr\Mocks\FixtureServer;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * The SDK sends its ordinary calls past Guzzle. Nobody may notice, so every case here goes both ways and has to end the
 * same.
 */
final class DirectCallsTest extends TestCase
{
    use CleanDaprEnvironment;

    private static ?FixtureServer $server = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        if (!HandlerStacks::curlUsable()) {
            self::markTestSkipped('Without ext-curl, Guzzle sends every call');
        }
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

    /** @return iterable<string, array{string}> */
    public static function answers(): iterable
    {
        foreach ([
            'ok', 'empty', 'http10', 'no-reason', 'refused', 'conflict', 'broken', 'busy', 'moved', 'unmodified', 'gzip',
            'chunked', 'trailer', 'informed', 'folded', 'bad-header', 'both-lengths', 'bad-status', 'no-http', 'silent',
            'half-head', 'half-body', 'slow-head', 'slow-body',
        ] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('answers')]
    public function testEveryAnswerEndsLikeThroughGuzzle(string $name): void
    {
        foreach (['GET', 'POST'] as $method) {
            foreach ([false, true] as $forwarded) {
                $options = ['forwarded' => $forwarded];
                self::assertSame(
                    $this->end($this->throughGuzzle(), $method, "/v1.0/{$name}", $options),
                    $this->end($this->directly(), $method, "/v1.0/{$name}", $options),
                );
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: array<string, mixed>}> */
    public static function requests(): iterable
    {
        yield 'read' => ['GET', '/v1.0/state/s/k'];
        yield 'query map' => ['GET', '/v1.0/state/s/k', ['query' => ['metadata.ttl' => '1 ü&', 'n' => 2]]];
        yield 'query string' => ['GET', '/v1.0/state/s/k', ['query' => 'key=a&key=b%20c']];
        yield 'encoded path' => ['GET', '/v1.0/state/s/a%2Fb%20c+d@e'];
        yield 'body' => ['POST', '/v1.0/state/s', ['body' => '[{"key":"k"}]']];
        yield 'put' => ['PUT', '/v1.0/actors/T/1/method/m', ['body' => '1']];
        yield 'patch' => ['PATCH', '/v1.0/x', ['body' => "\0binary\r\n"]];
        yield 'empty body' => ['POST', '/v1.0/publish/p/t', ['body' => '']];
        yield 'no body' => ['PUT', '/v1.0/x'];
        yield 'delete' => ['DELETE', '/v1.0/state/s/k', ['headers' => ['If-Match' => '"1"']]];
        yield 'headers' => ['POST', '/v1.0/x', [
            'headers' => ['content-type' => 'text/plain', 'X-A' => ['1', '2'], 'X-Empty' => '', 'Accept' => '*/*'],
            'body' => 'x',
        ]];
        yield 'foreign token' => ['GET', '/v1.0/x', ['headers' => ['Dapr-Api-Token' => 'other']]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('requests')]
    public function testEveryRequestLooksLikeGuzzles(string $method, string $path, array $options = []): void
    {
        putenv('DAPR_API_TOKEN=secret');
        $direct = DirectCalls::of($this->client())?->request($method, $path, $options);
        self::assertNotNull($direct, 'It should not take the way through Guzzle');

        self::assertSame(
            $this->received($this->throughGuzzle()->request($method, $path, $options)->wait()),
            $this->received($direct->wait()),
        );
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: array<string, mixed>}> */
    public static function unusualRequests(): iterable
    {
        yield 'stream' => ['GET', '/x', ['stream' => true]];
        yield 'caller-owned body' => ['POST', '/x', ['body' => \GuzzleHttp\Psr7\Utils::streamFor('x')]];
        yield 'large body' => ['POST', '/x', ['body' => str_repeat('x', 1_000_000)]];
        yield 'method' => ['HEAD', '/x'];
        yield 'framing header' => ['POST', '/x', ['headers' => ['Transfer-Encoding' => 'chunked']]];
        yield 'header with a line break' => ['GET', '/x', ['headers' => ['X' => "a\r\nY: b"]]];
        yield 'dot segments' => ['GET', '/v1.0/../x'];
        yield 'other host' => ['GET', '//example.com/x'];
        yield 'absolute URL' => ['GET', 'http://example.com/x'];
        yield 'unencoded path' => ['GET', '/a b'];
        yield 'query in the path' => ['GET', '/x?y=1'];
        yield 'nested query' => ['GET', '/x', ['query' => ['a' => ['b' => 1.5]]]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('unusualRequests')]
    public function testGuzzleSendsWhatIsUnusual(string $method, string $path, array $options = []): void
    {
        self::assertNull(DirectCalls::of($this->client())?->request($method, $path, $options));
    }

    public function testClientsThatNeedGuzzleKeepIt(): void
    {
        self::assertNotNull(DirectCalls::of(DaprHttpClient::sidecar(3500)));
        self::assertNull(DirectCalls::of(new Client(['base_uri' => 'http://localhost:3500'])));
        putenv('DAPR_HTTP_ENDPOINT=https://dapr.example.com');
        self::assertNull(DirectCalls::of(DaprHttpClient::fromEnvironment()));
        putenv('DAPR_HTTP_ENDPOINT=http://dapr.example.com');
        putenv('http_proxy=http://proxy:3128');
        try {
            self::assertNull(DirectCalls::of(DaprHttpClient::fromEnvironment()));
            putenv('no_proxy=dapr.example.com');
            self::assertNotNull(DirectCalls::of(DaprHttpClient::fromEnvironment()));
        } finally {
            putenv('http_proxy');
            putenv('no_proxy');
        }
    }

    public function testAMiddlewareAddedLaterSeesEveryCall(): void
    {
        $client = $this->client();
        $transport = new GuzzleTransport($client);
        $transport->request('GET', '/v1.0/ok')->wait();
        $seen = [];
        $client->getConfig('handler')->push(\GuzzleHttp\Middleware::history($seen));

        $transport->request('GET', '/v1.0/ok')->wait();

        self::assertCount(1, $seen);
    }

    public function testRetriesAndTheLogCoverAllAttemptsOfACall(): void
    {
        $log = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = "{$context['method']} {$context['uri']} " . ($context['status'] ?? $context['error']);
            }
        };
        $transport = new GuzzleTransport($this->client($log, retries: 1));

        $started = hrtime(true);
        $end = $this->end($transport, 'GET', '/v1.0/busy', ['query' => ['secret' => '1']]);
        $seconds = (hrtime(true) - $started) / 1e9;
        $this->end($transport, 'POST', '/v1.0/busy', []);
        $this->end($transport, 'GET', '/v1.0/silent', []);

        self::assertSame(DaprException::class, $end['class']);
        self::assertGreaterThan(0.09, $seconds, 'The backoff was not waited for');
        self::assertSame(
            ['GET /v1.0/busy 503', 'POST /v1.0/busy 503', 'GET /v1.0/silent GuzzleHttp\Exception\NetworkException'],
            $log->lines,
        );
    }

    public function testALoggerThatThrowsFailsItsOwnCallOnly(): void
    {
        $log = new class extends AbstractLogger {
            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($context['uri'] === '/v1.0/empty') {
                    throw new \RuntimeException('disk full');
                }
            }
        };
        $transport = new GuzzleTransport($this->client($log));
        $ok = $transport->request('GET', '/v1.0/ok');

        self::assertSame('disk full', $this->end($transport, 'GET', '/v1.0/empty', [])['message']);
        self::assertSame(200, $ok->wait()->getStatusCode());
    }

    public function testACancelledCallIsNeitherSentAgainNorKept(): void
    {
        $client = $this->client(retries: 5);
        $transport = new GuzzleTransport($client);

        [$status, $failure] = Concurrent::all(
            static fn(): int => \Dapr\Concurrency\Internal\Await::response($transport, 'GET', '/v1.0/ok')->getStatusCode(),
            static function () use ($transport): string {
                $call = $transport->request('GET', '/v1.0/busy');
                Concurrent::delay(0.05); // now it waits for its second attempt
                $call->cancel();

                return $call->getState();
            },
        );

        self::assertSame([200, 'rejected'], [$status, $failure]);
        self::assertSame(0, DirectCalls::of($client)?->inFlight());
    }

    public function testALargeAnswerDoesNotStayInMemory(): void
    {
        // fopen('php://temp') moves to a file above 2 MB, as with Guzzle
        $body = $this->directly()->request('GET', '/v1.0/ok')->wait()->getBody();

        self::assertSame('php://temp', $body->getMetadata('uri'));
    }

    private function client(?AbstractLogger $log = null, int $retries = 0): Client
    {
        return DaprHttpClient::sidecar(self::$server?->port, timeout: 0.3, logger: $log, retries: $retries);
    }

    private function directly(): GuzzleTransport
    {
        return new GuzzleTransport($this->client());
    }

    private function throughGuzzle(): GuzzleTransport
    {
        $client = $this->client();
        $client->getConfig('handler')->push(static fn(callable $next): callable => $next);

        return new GuzzleTransport($client);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function end(GuzzleTransport $transport, string $method, string $path, array $options): array
    {
        try {
            $response = $transport->request($method, $path, $options)->wait();
        } catch (\Throwable $failure) {
            $unify = static fn(string $message): string => (string) preg_replace('/\d+ milliseconds/', 'N ms', $message);
            $cause = $failure->getPrevious();

            return [
                'class' => $failure::class,
                'message' => $unify($failure->getMessage()),
                'code' => $failure->getCode(),
                'details' => $failure instanceof DaprException
                    ? [$failure->getStatusCode(), $failure->getDaprErrorCode(), $failure->getResponseBody()]
                    : $failure instanceof DaprThrowable,
                'cause' => $cause === null ? null : [$cause::class, $unify($cause->getMessage())],
            ];
        }

        return [
            'status' => $response->getStatusCode(),
            'reason' => $response->getReasonPhrase(),
            'version' => $response->getProtocolVersion(),
            'headers' => $response->getHeaders(),
            'position' => $response->getBody()->tell(),
            'body' => (string) $response->getBody(),
        ];
    }

    /**
     * @return array{string, list<string>, string} request line, sorted headers and body
     */
    private function received(\Psr\Http\Message\ResponseInterface $echo): array
    {
        [$head, $body] = explode("\r\n\r\n", (string) base64_decode((string) $echo->getBody(), true), 2);
        $lines = explode("\r\n", $head);
        $first = array_shift($lines);
        $lines = array_map(
            static fn(string $line): string => (string) preg_replace_callback(
                '/^[^:]+/',
                static fn(array $name): string => strtolower($name[0]),
                $line,
            ),
            $lines,
        );
        sort($lines);

        return [$first, $lines, $body];
    }
}
