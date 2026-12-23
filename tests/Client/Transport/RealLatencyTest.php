<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Transport;

use Closure;
use Dapr\Client\AppId;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\BinaryStoreHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\FixtureServer;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use ReflectionProperty;

final class RealLatencyTest extends TestCase
{
    /**
     * Guzzle streams bodies from 1,000,000 bytes on; smaller ones it reads into a string. From 1 MiB on it asks for a
     * "100 Continue", for which cURL would wait a second.
     */
    private const int STREAMED_BYTES = 1_000_000;

    private static ?FixtureServer $server = null;
    private static int $port = 0;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$server = FixtureServer::start(__DIR__ . '/latency-server.py');
        if (self::$server === null) {
            self::markTestSkipped('python3 is needed for the latency server');
        }
        self::$port = self::$server->port;
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->liveTasks());
        self::assertSame(0, Scheduler::get()->inFlight());
        self::assertSame(0, $this->openCurlHandles(), 'No cURL handle should outlive its call');
    }

    public function testFiveCallsOfOneLatencyTakeAboutOneLatency(): void
    {
        $this->requireCurl();
        $state = $this->state();

        $started = hrtime(true);
        $keys = Concurrent::all(...array_map(
            static fn(int $n): Closure => static fn(): string => $state->get('s', 'd300')->key,
            range(1, 5),
        ));
        $seconds = (hrtime(true) - $started) / 1e9;
        $this->report('5 calls of 0.30 s', sprintf('%.3f s', $seconds));

        self::assertSame(array_fill(0, 5, 'd300'), $keys);
        self::assertLessThan(0.45, $seconds, 'Five 0.3 s calls must not run serially (1.5 s)');
    }

    public function testRequestTimeoutInsideAGroupCancelsTheSiblings(): void
    {
        $this->requireCurl();
        $timingOut = $this->state(timeout: 0.15);
        $patient = $this->state(timeout: 5.0);
        $cancelled = 0;
        $sibling = static function () use ($patient, &$cancelled): mixed {
            try {
                return $patient->get('s', 'd3000');
            } catch (TaskCancelled $thrown) {
                ++$cancelled;

                throw $thrown;
            }
        };

        $started = hrtime(true);
        try {
            Concurrent::all(static fn(): mixed => $timingOut->get('s', 'd2000'), $sibling, $sibling);
            self::fail('Expected timeout to fail the group');
        } catch (SidecarUnavailable) {
        }
        $seconds = (hrtime(true) - $started) / 1e9;
        $this->report('timeout 0.15 s beside two 3 s calls with a 5 s deadline', sprintf(
            'group failed after %.3f s, %d siblings got TaskCancelled',
            $seconds,
            $cancelled,
        ));

        self::assertSame(2, $cancelled, 'Both siblings should be cancelled rather than timing out');
        self::assertLessThan(0.5, $seconds);
    }

    public function testFastFailureBesideASlowCallReturnsAtOnce(): void
    {
        $this->requireCurl();
        $state = $this->state();

        $started = hrtime(true);
        try {
            Concurrent::all(
                static fn(): mixed => $state->get('s', 'f80'),
                static fn(): mixed => $state->get('s', 'd2000'),
            );
            self::fail('Expected failure to be rethrown');
        } catch (DaprException $failure) {
            self::assertSame(500, $failure->getStatusCode());
        }
        $seconds = (hrtime(true) - $started) / 1e9;
        $this->report('failure at 0.08 s beside a 2 s call', sprintf('%.3f s', $seconds));

        self::assertLessThan(0.3, $seconds);
    }

    public function testRaceReturnsTheFirstAnswerAndCancelsTheSlowLosers(): void
    {
        $this->requireCurl();
        $state = $this->state();
        $cancelled = 0;
        $loser = static function () use ($state, &$cancelled): string {
            try {
                return $state->get('s', 'd2000')->key;
            } catch (TaskCancelled $thrown) {
                ++$cancelled;

                throw $thrown;
            }
        };

        $started = hrtime(true);
        $winner = Concurrent::race(static fn(): string => $state->get('s', 'd80')->key, $loser, $loser);
        $seconds = (hrtime(true) - $started) / 1e9;
        $this->report('race: 0.08 s answer beside two 2 s calls', sprintf(
            'won after %.3f s, %d losers got TaskCancelled',
            $seconds,
            $cancelled,
        ));

        self::assertSame('d80', $winner);
        self::assertSame(2, $cancelled, 'Both slow calls should be cancelled rather than timing out');
        self::assertLessThan(0.5, $seconds);
    }

    public function testUnavailableAnswerIsRetriedAfterItsBackoffThroughTheSdksOwnCurl(): void
    {
        $state = $this->state(retries: 2);

        $started = hrtime(true);
        try {
            Concurrent::all(static fn(): mixed => $state->get('s', 'u0'));
            self::fail('Expected persistent 503 to throw');
        } catch (DaprException $failure) {
            self::assertSame(503, $failure->getStatusCode());
        }
        $seconds = (hrtime(true) - $started) / 1e9;
        $this->report('503 with 2 retries (backoff 0.1 + 0.2 s)', sprintf('%.3f s', $seconds));

        self::assertGreaterThan(0.28, $seconds, 'Both backoff delays should elapse');
        self::assertLessThan(0.7, $seconds);
    }

    public function testStreamedCallsWorkInAGroupButTheSchedulerCannotPollThem(): void
    {
        $client = DaprHttpClient::sidecar(self::$port, timeout: 5.0);
        $store = new BinaryStoreHandler(new GuzzleTransport($client));

        $started = hrtime(true);
        $contents = Concurrent::all(
            static fn(): string => $store->getStream('s', 'd300')->getContents(),
            static fn(): string => $store->getStream('s', 'd300')->getContents(),
        );
        $seconds = (hrtime(true) - $started) / 1e9;
        $this->report('2 streamed calls of 0.30 s in one group', sprintf(
            '%.3f s (serial: Guzzle streams block)',
            $seconds,
        ));

        self::assertSame(['{"key":"d300"}', '{"key":"d300"}'], $contents);
        // Guzzle's stream handler runs the whole request inside the call, outside the cURL handle the scheduler polls
        self::assertGreaterThan(0.55, $seconds);
    }

    /**
     * @return iterable<string, array{Closure(InvokeHandler, StreamInterface): string}>
     */
    public static function invokeCallsWithAStream(): iterable
    {
        yield 'invokeMethod' => [
            static fn(InvokeHandler $invoke, StreamInterface $body): string => $invoke
                ->invokeMethod('POST', new AppId('app'), 'upload', $body, contentType: 'application/octet-stream')
                ->getBody()
                ->getContents(),
        ];
        yield 'invoke' => [
            static fn(InvokeHandler $invoke, StreamInterface $body): string => json_encode($invoke->invoke(
                'app',
                'upload',
                $body,
                headers: ['Content-Type' => 'application/octet-stream'],
            )),
        ];
    }

    /**
     * A caller's PSR-7 body is read by cURL while the scheduler polls, outside the task that owns it. Two tasks
     * sending the same stream must therefore run serially, because interleaved reads would corrupt both bodies.
     *
     * @param Closure(InvokeHandler, StreamInterface): string $call
     */
    #[DataProvider('invokeCallsWithAStream')]
    public function testAStreamBodyIsSentWhileTheCallBlocks(Closure $call): void
    {
        $this->requireCurl();
        $invoke = new InvokeHandler(new GuzzleTransport(DaprHttpClient::sidecar(self::$port, timeout: 5.0)));
        $bytes = random_bytes(self::STREAMED_BYTES);
        $body = Utils::streamFor($bytes);
        $expected = ['length' => strlen($bytes), 'sha1' => sha1($bytes)];

        $received = Concurrent::all(
            static fn(): string => $call($invoke, $body),
            static fn(): string => $call($invoke, $body),
        );

        self::assertSame(
            [$expected, $expected],
            array_map(static fn(string $json): mixed => json_decode($json, true), $received),
        );
    }

    public function testABinaryStoreUploadOfAStreamIsSentWhileTheCallBlocks(): void
    {
        $this->requireCurl();
        $store = new BinaryStoreHandler(new GuzzleTransport(DaprHttpClient::sidecar(self::$port, timeout: 5.0)));
        $body = Utils::streamFor(random_bytes(self::STREAMED_BYTES));

        $sent = Concurrent::all(static function () use ($store, $body): bool {
            $store->set('s', 'file', $body, overwrite: true);

            return true;
        }, static function () use ($store, $body): bool {
            $store->set('s', 'file', $body, overwrite: true);

            return true;
        });

        self::assertSame([true, true], $sent, 'Concurrent sends sharing a stream must not interleave');
    }

    #[Group('probe')]
    public function testFiveThousandTasksKeepMemoryBoundedAndLeakNoHandles(): void
    {
        $this->requireCurl();
        $state = $this->state(timeout: null);
        $tasks = static fn(): array => array_map(
            static fn(int $n): Closure => static fn(): string => $state->get('s', 'd0')->key,
            range(1, 5000),
        );
        // one warm-up round of the same size, so the measured rounds start from a settled allocator
        Concurrent::all(...$tasks());
        gc_collect_cycles();
        $before = memory_get_usage();
        $rssBefore = $this->kibibytes('VmRSS');
        $peaks = [];
        $started = hrtime(true);
        for ($round = 0; $round < 3; ++$round) {
            $results = Concurrent::all(...$tasks());
            self::assertCount(5000, $results);
            unset($results);
            gc_collect_cycles();
            $peaks[] = memory_get_peak_usage();
        }
        $seconds = (hrtime(true) - $started) / 1e9;
        $after = memory_get_usage();
        $rssAfter = $this->kibibytes('VmRSS');
        $this->report('5,000 tasks x 3 rounds', sprintf(
            '%.1f s, PHP heap retained %+d KiB, heap peak %.1f MiB, RSS %d MiB before / %d MiB after, peak RSS %d MiB',
            $seconds,
            ($after - $before) / 1024,
            max($peaks) / 1048576,
            $rssBefore / 1024,
            $rssAfter / 1024,
            $this->kibibytes('VmHWM') / 1024,
        ));

        self::assertLessThan(512 * 1024, $after - $before, 'Memory growth should stay bounded');
    }

    /** These tests measure the SDK's polled cURL handle; without ext-curl its calls block by design. */
    private function requireCurl(): void
    {
        if (!HandlerStacks::curlUsable()) {
            self::markTestSkipped('ext-curl is not available: calls are not polled');
        }
    }

    private function state(?float $timeout = 5.0, int $retries = 0): StateHandler
    {
        $client = DaprHttpClient::sidecar(self::$port, timeout: $timeout, retries: $retries);

        return new StateHandler(new GuzzleTransport($client));
    }

    private function openCurlHandles(): int
    {
        $open = 0;
        $tickers = new ReflectionProperty(Scheduler::class, 'tickers')->getValue(Scheduler::get());
        foreach ($tickers as $ticker => $_) {
            if (!$ticker instanceof \Dapr\Client\Internal\CurlTicker) {
                continue;
            }
            $multi = new ReflectionProperty($ticker, 'multi')->getValue($ticker);
            self::assertInstanceOf(CurlMultiHandler::class, $multi);
            $open += count(new ReflectionProperty(CurlMultiHandler::class, 'handles')->getValue($multi));
        }

        return $open;
    }

    /** A `VmRSS` or `VmHWM` line of /proc/self/status, which also counts the fibers' C stacks that PHP's heap does not. */
    private function kibibytes(string $field): int
    {
        preg_match('/^' . $field . ':\s+(\d+) kB/m', (string) file_get_contents('/proc/self/status'), $match);

        return (int) ($match[1] ?? 0);
    }

    private function report(string $what, string $measured): void
    {
        if (getenv('DAPR_PROBE_REPORT') !== false) {
            fwrite(STDERR, "\n[probe] {$what}: {$measured}\n");
        }
    }
}
