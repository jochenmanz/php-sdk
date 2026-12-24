<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Client\SidecarConfig;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class BlockingActivityTest extends TestCase
{
    /** Only when PHP starts can a function be switched off. */
    private const string WITHOUT_SECOND_PROCESS = <<<'PHP'
        require $argv[1];
        $sidecar = new Dapr\Tests\Mocks\GrpcListener(onMessage: static function ($server, int $stream, string $path): void {
            if (str_ends_with($path, 'GetWorkItems')) {
                $server->respond($stream, new Dapr\Grpc\Internal\Codec()->encode('WorkItem', ['activityRequest' => ['name' => 'Charge']]));

                return;
            }
            $server->respond($stream, '');
            $server->end($stream);
        });
        $worker = null;
        $registry = new Dapr\Workflow\Registry()->activity('Charge', static function () use (&$worker): void {
            echo 'charged';
            $worker->stop();
        });
        $worker = Dapr\Workflow\WorkflowWorker::inProcess($registry, sidecar: new Dapr\Client\SidecarConfig(grpcEndpoint: "127.0.0.1:{$sidecar->port}"));
        $worker->run();
        PHP;

    /** Nobody could tell otherwise why Dapr repeats an activity without end. */
    public function testAWorkerThatMustNotBlockForLongSaysSoAndWorks(): void
    {
        $worker = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=proc_open', '-d', 'error_log=', '-d', 'log_errors=1', '-r', self::WITHOUT_SECOND_PROCESS, dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [['null'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($worker);
        $output = stream_get_contents($pipes[1]);
        $log = (string) stream_get_contents($pipes[2]);
        proc_close($worker);

        self::assertSame('charged', $output, $log);
        self::assertStringContainsString('proc_open()', $log);
    }

    /**
     * The sidecar would otherwise close the connection, lose the result, and charge the customer again and again.
     */
    public function testAnActivityThatBlocksForLongRunsOnceAndItsResultArrives(): void
    {
        $sidecar = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/pinging-sidecar.php'], [['null'], ['pipe', 'w']], $pipes);
        self::assertIsResource($sidecar);
        $port = (int) fgets($pipes[1]);
        $charged = 0;
        $worker = null;
        $registry = new Registry()->activity('Charge', static function () use (&$charged, &$worker): string {
            $charged++;
            usleep(1_800_000);
            $worker?->stop();

            return 'receipt';
        });
        $worker = WorkflowWorker::inProcess($registry, sidecar: new SidecarConfig(grpcEndpoint: "127.0.0.1:{$port}"), logger: new NullLogger());

        $worker->run();

        self::assertSame('"receipt"', stream_get_contents($pipes[1]));
        self::assertSame(1, $charged);
        proc_close($sidecar);
    }
}
