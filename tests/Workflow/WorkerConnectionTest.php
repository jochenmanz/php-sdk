<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Workflow\Registry;
use ReflectionProperty;

final class WorkerConnectionTest extends WorkflowWorkerTestCase
{
    private ?\Closure $onStopping = null;


    /**
     * Exceeds the worker's failure threshold, with work whose result can no longer be reported.
     *
     * @param Closure(GrpcServer, int, string): void $close called for every call except Hello
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orderlyCloses')]
    public function testConnectionsThatCloseInGoodOrderAreNoFailures(Closure $close): void
    {
        $draining = static fn(): GrpcServer => new GrpcServer(static function (GrpcServer $server, int $stream, string $path) use ($close): void {
            $path === self::HELLO ? self::answer($server, $stream) : $close($server, $stream, $path);
        });

        $ran = $this->serveLongWork(array_map($draining, range(1, 6)));

        self::assertNotContains('buffered', $ran, 'Buffered item result cannot be reported');
    }

    /** @return iterable<string, array{Closure(GrpcServer, int, string): void}> */
    public static function orderlyCloses(): iterable
    {
        $goAway = static fn(int $last): string => \Dapr\Grpc\Internal\Http2\Frame::encode(7, 0, 0, pack('NN', $last, 0));
        $items = static fn(GrpcServer $server, int $stream) => $server->respond(
            $stream,
            self::activity('Long', 1),
            self::activity('Buffered', 2),
        );

        yield 'open calls may finish' => [static function (GrpcServer $server, int $stream) use ($items, $goAway): void {
            $items($server, $stream);
            $server->raw($goAway($stream));
        }];
        yield 'open calls end with GOAWAY' => [static function (GrpcServer $server, int $stream) use ($items, $goAway): void {
            $items($server, $stream);
            $end = \Dapr\Grpc\Internal\Http2\Frame::encode(1, 5, $stream, GrpcServer::block(['grpc-status' => '0']));
            $server->raw($goAway($stream) . $end);
        }];
        yield 'socket closes immediately' => [static function (GrpcServer $server, int $stream) use ($items, $goAway): void {
            $items($server, $stream);
            $server->close($goAway($stream));
        }];
        yield 'result in flight' => [static function (GrpcServer $server, int $stream, string $path) use ($goAway): void {
            $path === self::GET_WORK_ITEMS
                ? $server->respond($stream, self::activity('Last', 1))
                : $server->raw($goAway($stream - 2));
        }];
    }

    public function testALostConnectionEndsTheWorkThatCannotBeReported(): void
    {
        $lost = new GrpcServer(static function (GrpcServer $server, int $stream, string $path): void {
            if ($path === self::HELLO) {
                self::answer($server, $stream);

                return;
            }
            $server->respond($stream, self::activity('Long', 1), self::activity('Buffered', 2));
            $server->close();
        });

        self::assertSame(['long', 'last'], $this->serveLongWork([$lost]));
    }

    /**
     * A proxy may end the stream while keeping the connection open; the sidecar rejects results in that case too.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([0])]
    #[\PHPUnit\Framework\Attributes\TestWith([14])]
    public function testAStreamThatEndsAloneEndsTheWorkFromIt(int $status): void
    {
        $ended = new GrpcServer(static function (GrpcServer $server, int $stream, string $path) use ($status): void {
            self::assertStringNotContainsString('Complete', $path);
            if ($path === self::HELLO) {
                self::answer($server, $stream);

                return;
            }
            $server->respond($stream, self::activity('Long', 1), self::activity('Buffered', 2));
            $server->end($stream, $status);
        });

        self::assertNotContains('buffered', $this->serveLongWork([$ended]));
    }

    public function testAnItemThatArrivesWithAStopIsLeftToTheNextWorker(): void
    {
        $ran = [];
        $registry = new Registry()->activity('Stop', function (int|\Dapr\Workflow\ActivityContext $_, int $number) use (&$ran): void {
            $ran[] = $number;
            Concurrent::delay(0.02);
            // Not read before the round in which this slot resumes
            $frame = pack('CNa*', 0, strlen($item = self::activity('Stop', 2, '2')), $item);
            fwrite(
                new ReflectionProperty(GrpcServer::class, 'socket')->getValue($this->sidecars[0]),
                \Dapr\Grpc\Internal\Http2\Frame::encode(0, 0, 3, $frame),
            );
            $this->sidecars[0]->client->tick();
            $this->loop?->stop();
        });

        $this->serve($registry, [$this->sidecar([self::activity('Stop', 1, '1')])], concurrency: 2);

        self::assertSame([1], $ran);
    }

    public function testConnectionsThatEndWithAnErrorAreFailures(): void
    {
        $broken = static fn(): GrpcServer => new GrpcServer(static function (GrpcServer $server, int $stream, string $path): void {
            $path === self::HELLO
                ? self::answer($server, $stream)
                : $server->write(\Dapr\Grpc\Internal\Http2\Frame::GOAWAY, 0, 0, pack('NN', $stream, 11));
        });

        $this->expectException(SidecarUnavailable::class);
        $this->expectExceptionMessage('HTTP/2 error 11');
        $this->serve(new Registry(), array_map($broken, range(1, 5)));
    }

    public function testAConnectionThatClosesDuringAStopEndsTheWorkOnIt(): void
    {
        $server = $this->sidecar([self::activity('Stopping', 1)]);
        $this->onStopping = function () use ($server): void {
            $this->loop?->stop();
            $server->write(\Dapr\Grpc\Internal\Http2\Frame::GOAWAY, 0, 0, pack('NN', 1, 0));
        };

        self::assertSame(['stopping'], $this->serveLongWork([$server], isStopped: true));
    }

    public function testWorkThatArrivesWithAStopIsLeftToTheNextWorker(): void
    {
        $draining = new GrpcServer(function (GrpcServer $server, int $stream, string $path): void {
            if ($path === self::HELLO) {
                self::answer($server, $stream);

                return;
            }
            $server->respond($stream, self::activity('Long', 1));
            $this->loop?->stop();
            $server->write(\Dapr\Grpc\Internal\Http2\Frame::GOAWAY, 0, 0, pack('NN', $stream, 0));
        });

        self::assertSame([], $this->serveLongWork([$draining], isStopped: true));
    }

    /**
     * @param list<GrpcServer> $sidecars each delivers work that must not delay the next connection
     *
     * @return list<string> the activities that began
     */
    private function serveLongWork(array $sidecars, bool $isStopped = false): array
    {
        $ran = [];
        $registry = new Registry()
            ->activity('Long', static function () use (&$ran): void {
                $ran[] = 'long';
                Concurrent::delay(20);
            })
            ->activity('Stopping', function () use (&$ran): void {
                $ran[] = 'stopping';
                ($this->onStopping)();
                Concurrent::delay(20);
            })
            ->activity('Buffered', static function () use (&$ran): void {
                $ran[] = 'buffered';
            })
            ->activity('Last', static function () use (&$ran): void {
                $ran[] = 'last';
            });
        $began = hrtime(true);

        $this->serve($registry, [...$sidecars, $this->sidecar([self::activity('Last', 3)])], stopAfter: 1);

        self::assertSame($isStopped ? [] : [3], array_column($this->reported, 'taskId'));
        self::assertLessThan(5, (hrtime(true) - $began) / 1e9);

        return $ran;
    }
}
