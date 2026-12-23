<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Exceptions\DaprException;
use Dapr\Workflow\WorkflowStatus;
use PHPUnit\Framework\TestCase;

/**
 * An app without workflows of its own manages those of another app.
 */
class WorkflowManagementIntegrationTest extends TestCase
{
    /** @var resource|null */
    private $worker = null;

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->worker !== null) {
            proc_terminate($this->worker);
            proc_close($this->worker);
        }
    }

    public function testAnAppManagesTheWorkflowsOfAnother(): void
    {
        $null = ['file', '/dev/null', 'w'];
        $worker = proc_open([PHP_BINARY, __DIR__ . '/workflow-worker.php'], [1 => $null, 2 => $null], $pipes, env_vars: [
            'TEST_APP' => 'other',
            'DAPR_HTTP_PORT' => getenv('DAPR_TEST_OTHER_HTTP_PORT') ?: '3502',
            'DAPR_GRPC_PORT' => getenv('DAPR_TEST_OTHER_GRPC_PORT') ?: '3512',
        ] + getenv());
        self::assertIsResource($worker);
        $this->worker = $worker;
        $client = DaprClient::create(timeout: 20.0);
        $client->sidecar->awaitStarted(maxAttempts: 30);
        $own = $client->workflow;
        $others = $own->forApp('other-app');

        $id = $this->onceConnected(static fn(): string => $others->schedule('Everything', ['numbers' => [2]]));
        $others->waitForStart($id, timeoutSeconds: 20);
        $others->suspend($id);
        self::assertSame(WorkflowStatus::Suspended, $others->getState($id)->runtimeStatus);
        $others->resume($id);
        $others->raiseEvent($id, 'approved', 'yes');
        self::assertSame([4], $others->waitForCompletion($id, timeoutSeconds: 30)->getOutput()['doubled']);

        $again = $others->rerun($id, fromEventId: 1);
        $others->terminate($again);
        self::assertSame(WorkflowStatus::Terminated, $others->waitForCompletion($again, timeoutSeconds: 30)->runtimeStatus);

        $others->purge($id);
        $this->expectException(DaprException::class); // it is gone
        $others->getState($id);
    }

    public function testAWorkflowStartsAtItsTime(): void
    {
        $workflows = DaprClient::create(timeout: 20.0)->workflow;
        $this->worker = proc_open(
            [PHP_BINARY, __DIR__ . '/workflow-worker.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: ['TEST_APP' => 'this'] + getenv(),
        );
        $startAt = null;
        $id = $this->onceConnected(static function () use ($workflows, &$startAt): string {
            $startAt = new DateTimeImmutable('+3 seconds');

            return $workflows->schedule('AppId', startAt: $startAt);
        });

        self::assertSame(WorkflowStatus::Pending, $workflows->getState($id)->runtimeStatus);
        self::assertSame('this', $workflows->waitForCompletion($id, timeoutSeconds: 30)->getOutput());
        self::assertGreaterThanOrEqual($startAt, new DateTimeImmutable());
    }

    /**
     * Dapr refuses operations until the worker of the app has connected.
     *
     * @param Closure(): string $start
     */
    private function onceConnected(Closure $start): string
    {
        for ($try = 1; true; $try++) {
            try {
                return $start();
            } catch (DaprException $refusal) {
                $try < 50 ? usleep(200_000) : throw $refusal;
            }
        }
    }
}
