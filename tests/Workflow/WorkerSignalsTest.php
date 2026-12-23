<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\GrpcException;
use Dapr\Grpc\GrpcStatus;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Workflow\Registry;
use ReflectionProperty;

final class WorkerSignalsTest extends WorkflowWorkerTestCase
{
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    public function testOneSignalStopsAllWorkersOfTheProcess(): void
    {
        $before = pcntl_signal_get_handler(SIGTERM);
        $ours = static function (): void {};
        pcntl_signal(SIGTERM, $ours);
        $registry = new Registry()->activity('Signal', static function (): void {
            Concurrent::delay(0.02);
            // Twice, as when a parent process passes on the signal that the whole group got
            posix_kill(posix_getpid(), SIGTERM);
            posix_kill(posix_getpid(), SIGTERM);
            Concurrent::delay(0.02);
        });
        $first = $this->loop($registry, [$busy = $this->sidecar([self::activity('Signal', 1)])]);
        $second = $this->loop($registry, [$quiet = $this->sidecar([])]);
        $this->sidecars = [$busy, $quiet];

        try {
            Concurrent::all($first->run(...), $second->run(...));

            self::assertCount(1, $this->reported);
            self::assertSame($ours, pcntl_signal_get_handler(SIGTERM));
        } finally {
            pcntl_signal(SIGTERM, $before);
        }
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    public function testAFailureAfterASignalAlsoWaitsForItsRepeats(): void
    {
        $previous = pcntl_signal_get_handler(SIGTERM);
        $refusing = new GrpcServer(static function (GrpcServer $server, int $stream): void {
            posix_kill(posix_getpid(), SIGTERM);
            $server->end($stream, 16, 'no token');
        });
        $began = hrtime(true);
        try {
            $this->serve(new Registry(), [$refusing]);
            self::fail('Expected the rejected token to throw');
        } catch (GrpcException $failure) {
            self::assertSame(GrpcStatus::UNAUTHENTICATED, $failure->status);
        }

        self::assertGreaterThan(0.45, (hrtime(true) - $began) / 1e9);
        self::assertSame($previous, pcntl_signal_get_handler(SIGTERM));
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    public function testHandlersOfTheAppAndIgnoredSignalsAreLeftAlone(): void
    {
        $previous = [SIGTERM => pcntl_signal_get_handler(SIGTERM), SIGINT => pcntl_signal_get_handler(SIGINT)];
        $loop = $this->loop(new Registry(), []);
        $worker = new ReflectionProperty($loop, 'worker')->getValue($loop);
        $ofTheApp = static function (): void {};
        try {
            pcntl_signal(SIGINT, SIG_IGN);
            \Dapr\Worker\Internal\StopSignals::watch($worker);
            self::assertSame(SIG_IGN, pcntl_signal_get_handler(SIGINT));
            pcntl_signal(SIGTERM, $ofTheApp);
            \Dapr\Worker\Internal\StopSignals::unwatch($worker);
            self::assertSame($ofTheApp, pcntl_signal_get_handler(SIGTERM));
        } finally {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
        }
    }

    /**
     * Repeated signals do not end the process while it stops, and a later one always does.
     */
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\TestWith(['repeated', '[true,false]'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['hanging', ''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['hanging with a previous handler', ''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['overlapping', '[true,false]'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['overlapping at once', '[true,false]'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['hanging after an overlap', ''])]
    public function testALaterSignalEndsTheProcess(string $case, string $output): void
    {
        $process = proc_open(
            ['timeout', '-s', 'KILL', '5', PHP_BINARY, __DIR__ . '/../Fixtures/signalled-worker.php', $case],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        self::assertSame($output, stream_get_contents($pipes[1]));
        // `timeout` ends the way its child did, which PHP reports as the plain signal number or as the shell's status
        self::assertContains(proc_close($process), [SIGTERM, 128 + SIGTERM]);
    }
}
