<?php

declare(strict_types=1);

namespace Dapr\Tests\Worker;

use Closure;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Worker\Internal\ReconnectBackoff;
use Dapr\Worker\Internal\StreamSession;
use Dapr\Worker\Internal\StreamWorker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Does on each connection what the test wants, and stops the worker after the last one. */
final class ScriptedSession implements StreamSession
{
    public ?StreamWorker $worker = null;

    /** @var list<Channel> */
    public array $channels = [];

    /** @var list<float> seconds, when each connection began */
    public array $began = [];

    /** @param list<Closure(Channel): void> $connections */
    public function __construct(
        private array $connections,
    ) {}

    #[\Override]
    public function serve(Channel $channel, Closure $isRunning): void
    {
        $this->channels[] = $channel;
        $this->began[] = hrtime(true) / 1e9;
        $connection = array_shift($this->connections);
        if ($this->connections === []) {
            $this->worker?->stop();
        }
        $connection === null || $connection($channel);
    }

    #[\Override]
    public function release(): void {}

    #[\Override]
    public function isPermanent(DaprException $failure): bool
    {
        return false;
    }
}

/**
 * When a worker connects again, and when it gives up.
 */
final class StreamWorkerTest extends TestCase
{
    /** @var list<GrpcServer> kept alive, because the scheduler holds its tickers weakly */
    private array $sidecars = [];

    public function testTheTimeBetweenAttemptsDoublesUntilTheWorkerGivesUp(): void
    {
        $session = new ScriptedSession(array_fill(0, 9, self::fails(...)));
        try {
            $this->runWorker($session, firstDelayMs: 20);
            self::fail('The process manager must learn that the sidecar stays away');
        } catch (SidecarUnavailable) {
        }

        self::assertCount(5, $session->began);
        foreach ([0.02, 0.04, 0.08, 0.16] as $index => $delay) {
            self::assertGreaterThanOrEqual($delay - 0.002, $session->began[$index + 1] - $session->began[$index]);
        }
    }

    public function testAConnectionThatWorkedMakesUpForEarlierFailures(): void
    {
        $session = new ScriptedSession([
            ...array_fill(0, 4, self::fails(...)),
            self::works(...),
            ...array_fill(0, 4, self::fails(...)),
            self::works(...),
        ]);
        $this->runWorker($session);

        self::assertCount(10, $session->channels);
    }

    public function testAConnectionThatHasLastedMakesUpForEarlierFailuresEvenIfItFailsInTheEnd(): void
    {
        $backoff = new ReconnectBackoff(3, stableAfterMs: 60_000);
        $backoff->failed(0);
        $backoff->failed(59_999);
        self::assertSame(1, $backoff->failed(60_000));
        self::assertFalse($backoff->exhausted());
    }

    /** As at each update of Dapr in Kubernetes. */
    public function testASidecarThatRestartsInOrderIsNoFailure(): void
    {
        $restarts = function (Channel $channel): void {
            self::works($channel);
            $sidecar = $this->sidecars[array_key_last($this->sidecars)];
            $sidecar->write(Frame::GOAWAY, 0, 0, pack('NN', 1, 0));
            self::assertTrue($channel->hasDrained());
            self::fails();
        };
        $session = new ScriptedSession([...array_fill(0, 7, $restarts), self::works(...)]);
        $this->runWorker($session);

        self::assertCount(8, $session->channels);
    }

    public function testNoConnectionStaysOpen(): void
    {
        $session = new ScriptedSession([self::works(...), self::fails(...), self::works(...)]);
        $this->runWorker($session);

        self::assertSame([false, false, false], array_map(static fn(Channel $channel): bool => $channel->acceptsCalls(), $session->channels));
    }

    private function runWorker(ScriptedSession $session, int $firstDelayMs = 1): void
    {
        $session->worker = new StreamWorker('test', function (): Channel {
            $this->sidecars[] = $sidecar = new GrpcServer(static function (GrpcServer $server, int $stream): void {
                $server->respond($stream, '');
                $server->end($stream);
            });

            return new Channel($sidecar->client);
        }, $session, new NullLogger(), $firstDelayMs);
        $session->worker->run();
    }

    private static function works(Channel $channel): void
    {
        $channel->send('/TaskHubSidecarService/Hello', '');
    }

    private static function fails(): never
    {
        throw new SidecarUnavailable('The connection is lost');
    }
}
