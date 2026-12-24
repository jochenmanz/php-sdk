<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Workflow\Registry;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('pcntl')]
final class WorkerSignalsTest extends WorkflowWorkerTestCase
{
    public function testHandlersOfTheAppAndIgnoredSignalsAreLeftAlone(): void
    {
        $previous = [SIGTERM => pcntl_signal_get_handler(SIGTERM), SIGINT => pcntl_signal_get_handler(SIGINT)];
        $ofTheApp = static function (): void {};
        $whileWorking = null;
        $registry = new Registry()->activity('Install', static function () use ($ofTheApp, &$whileWorking): void {
            $whileWorking = pcntl_signal_get_handler(SIGINT);
            pcntl_signal(SIGTERM, $ofTheApp);
        });
        try {
            pcntl_signal(SIGINT, SIG_IGN);
            $this->serve($registry, [$this->sidecar([self::activity('Install', 1)])], stopAfter: 1);

            self::assertSame(SIG_IGN, $whileWorking);
            self::assertSame([$ofTheApp, SIG_IGN], [pcntl_signal_get_handler(SIGTERM), pcntl_signal_get_handler(SIGINT)]);
        } finally {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
        }
    }

    /**
     * Repeated signals do not end the process while it stops, and a later one always does.
     */
    public function testTheFirstSignalStopsTheWorkersAndALaterOneEndsTheProcess(): void
    {
        $cases = [ // of `signalled-worker.php`, and what it prints
            'repeated' => '[true,false]',
            'two workers' => 'handler of the app is back[true,false]',
            'refused token' => 'UNAUTHENTICATED[true,false]',
            'hanging' => '',
            'hanging with a previous handler' => '',
            'overlapping' => '[true,false]',
            'overlapping at once' => '[true,false]',
            'hanging after an overlap' => '',
        ];
        // Each process waits for real signals, so they all run at once.
        $running = [];
        foreach (array_keys($cases) as $case) {
            $process = proc_open(
                ['timeout', '-s', 'KILL', '10', PHP_BINARY, __DIR__ . '/../Fixtures/signalled-worker.php', $case],
                [1 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $running[$case] = [$process, $pipes[1]];
        }

        $ended = [];
        foreach ($running as $case => [$process, $pipe]) {
            $ended[$case] = [stream_get_contents($pipe), proc_close($process)];
        }
        foreach ($cases as $case => $output) {
            self::assertSame($output, $ended[$case][0], $case);
            // `timeout` ends the way its child did, which PHP reports as the plain signal number or as the shell's status
            self::assertContains($ended[$case][1], [SIGTERM, 128 + SIGTERM], $case);
        }
    }
}
