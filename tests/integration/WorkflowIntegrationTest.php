<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use PHPUnit\Framework\TestCase;

/**
 * Workflows that a PHP worker serves for a real sidecar. The worker finds its gRPC port through `DAPR_GRPC_PORT`.
 */
class WorkflowIntegrationTest extends TestCase
{
    private const string APP = '127.0.0.1:9503';

    /** @var list<resource> */
    private array $processes = [];

    private DaprClient $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = DaprClient::create(timeout: 20.0);
        $this->client->sidecar->awaitSidecarStarted(maxRetries: 30);
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(proc_terminate(...), $this->processes);
        array_map(proc_close(...), $this->processes);
        $this->processes = [];
    }

    public function testAWorkflowWithEverythingCompletes(): void
    {
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);
        $id = $this->client->workflow->scheduleNewWorkflow('Everything', input: ['numbers' => [1, 2, 3]]);
        $running = $this->client->workflow->waitForWorkflowStart($id, timeoutSeconds: 20);
        self::assertSame(WorkflowStatus::RUNNING, $running->runtimeStatus);

        $this->client->workflow->raiseEvent($id, 'approved', ['by' => 'ada ü']);
        $state = $this->finish($id);

        self::assertSame(WorkflowStatus::COMPLETED, $state->runtimeStatus);
        self::assertSame(
            ['doubled' => [2, 4, 6], 'child' => 4, 'retried' => 'third time', 'event' => ['by' => 'ada ü']],
            $state->getOutput(),
        );
        self::assertSame('started', $state->getCustomStatus());
    }

    public function testAResultTheSidecarCannotTakeFailsTheWorkflow(): void
    {
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);

        $state = $this->finish($this->client->workflow->scheduleNewWorkflow('TooLarge'));

        self::assertSame(WorkflowStatus::FAILED, $state->runtimeStatus);
        self::assertStringContainsString('too large', (string) $state->getFailureMessage());
    }

    public function testAnotherWorkerTakesOverFromOneThatDied(): void
    {
        $first = $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);
        $id = $this->client->workflow->scheduleNewWorkflow('Everything', input: ['numbers' => [5]]);
        $this->client->workflow->waitForWorkflowStart($id, timeoutSeconds: 20);
        proc_terminate($first, 9);
        $this->client->workflow->raiseEvent($id, 'approved', true);
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php']);

        self::assertSame([10], $this->finish($id)->getOutput()['doubled']);
    }

    public function testADispatchingWorkerRunsTheWorkInTheApp(): void
    {
        $this->start([PHP_BINARY, '-S', self::APP, __DIR__ . '/workflow-app.php']);
        $this->start([PHP_BINARY, __DIR__ . '/workflow-worker.php', 'http://' . self::APP]);

        $state = $this->finish($this->client->workflow->scheduleNewWorkflow('Where'));

        self::assertSame('cli-server', $state->getOutput());
    }

    private function finish(string $id): WorkflowState
    {
        return $this->client->workflow->waitForWorkflowCompletion($id, timeoutSeconds: 30);
    }

    /**
     * @param list<string> $command
     *
     * @return resource
     */
    private function start(array $command)
    {
        $null = ['file', '/dev/null', 'w'];
        $process = proc_open($command, [1 => $null, 2 => $null], $pipes, env_vars: ['APP_API_TOKEN' => 'secret'] + getenv());
        self::assertIsResource($process);

        return $this->processes[] = $process;
    }
}
