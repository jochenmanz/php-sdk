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
