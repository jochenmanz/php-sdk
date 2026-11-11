<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\DaprHttpClient;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

// @mago-expect lint:too-many-methods — one test per workflow scenario run against daprd
class WorkflowIntegrationTest extends TestCase
{
    private mixed $workerProcess = null;
    private Client $daprHttpClient;
    private WorkflowHandler $workflowHandler;

    protected function setUp(): void
    {
        if (!extension_loaded('grpc')) {
            self::markTestSkipped('The workflow integration test requires ext-grpc.');
        }

        $this->daprHttpClient = DaprHttpClient::create([
            'base_uri' => getenv('DAPR_HTTP_URL') ?: 'http://localhost:3500',
            'timeout' => 30.0,
        ]);
        self::assertSame(204, $this->daprHttpClient->get('/v1.0/healthz')->getStatusCode());

        $this->workflowHandler = new WorkflowHandler(
            $this->daprHttpClient,
            new PromiseHandler(),
        );

        $this->workerProcess = proc_open(
            [PHP_BINARY, __DIR__ . '/workflow-worker.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'a'],
                2 => ['file', '/dev/null', 'a'],
            ],
            $pipes,
            dirname(__DIR__, 2),
        );

        self::assertIsResource($this->workerProcess, 'Unable to start the workflow worker process.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->workerProcess)) {
            proc_terminate($this->workerProcess);
            for ($attempt = 0; $attempt < 20; $attempt++) {
                if (!proc_get_status($this->workerProcess)['running']) {
                    break;
                }
                usleep(100_000);
            }
            if (proc_get_status($this->workerProcess)['running']) {
                proc_terminate($this->workerProcess, 9);
            }
            proc_close($this->workerProcess);
        }

    }

    public function testWorkflowLifecycle(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));
        $this->workflowHandler->startWorkflow('IntegrationWaitForEvent', instanceId: $instanceId);
        try {
            $this->waitForStatus($instanceId, WorkflowStatus::RUNNING);

            $this->workflowHandler->pauseWorkflow($instanceId);
            $this->waitForStatus($instanceId, WorkflowStatus::SUSPENDED);

            $this->workflowHandler->resumeWorkflow($instanceId);
            $this->waitForStatus($instanceId, WorkflowStatus::RUNNING);

            $eventData = ['approved' => true, 'source' => 'integration-test'];
            $this->workflowHandler->raiseWorkflowEvent($instanceId, 'complete', $eventData);
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);
            $output = json_decode(
                $completed->properties['dapr.workflow.output'] ?? 'null',
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::assertSame($eventData, $output);
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }

        $terminatedId = 'integration-' . bin2hex(random_bytes(8));
        $this->workflowHandler->startWorkflow('IntegrationWaitForEvent', instanceId: $terminatedId);
        try {
            $this->waitForStatus($terminatedId, WorkflowStatus::RUNNING);
            $this->workflowHandler->terminateWorkflow($terminatedId);
            $this->waitForStatus($terminatedId, WorkflowStatus::TERMINATED);
        } finally {
            $this->workflowHandler->purgeWorkflow($terminatedId);
        }
    }

    public function testChildWorkflowLifecycle(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));
        $input = ['value' => 'child-workflow'];

        $this->workflowHandler->startWorkflow('IntegrationParent', $input, $instanceId);
        try {
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);
            $output = json_decode(
                $completed->properties['dapr.workflow.output'] ?? 'null',
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::assertSame($input, $output['parent']['child'] ?? null);
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }
    }

    public function testExternalEventTimeoutLifecycle(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));

        $this->workflowHandler->startWorkflow('IntegrationWaitWithTimeout', instanceId: $instanceId);
        try {
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);
            $output = json_decode(
                $completed->properties['dapr.workflow.output'] ?? 'null',
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::assertSame(['timedOut' => true], $output);
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }
    }

    public function testExternalEventWinsAgainstItsTimeout(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));
        $eventData = ['approved' => true];

        $this->workflowHandler->startWorkflow('IntegrationWaitWithEventTimeout', instanceId: $instanceId);
        try {
            $this->waitForStatus($instanceId, WorkflowStatus::RUNNING);
            $this->workflowHandler->raiseWorkflowEvent($instanceId, 'complete', $eventData);
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);
            $output = json_decode(
                $completed->properties['dapr.workflow.output'] ?? 'null',
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::assertSame(['event' => $eventData], $output);
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }
    }

    public function testFanOutResultsFollowTheInputOrder(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));

        $this->workflowHandler->startWorkflow(
            'IntegrationFanOut',
            ['numbers' => ['a' => 1, 'b' => 2, 'c' => 3]],
            $instanceId,
        );
        try {
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);
            $output = json_decode(
                $completed->properties['dapr.workflow.output'] ?? 'null',
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::assertSame(['a', 'b', 'c'], array_keys($output));
            self::assertSame([2, 4, 6], array_values($output));
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }
    }

    public function testWhenAnyEventBeatsTheTimer(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));
        $eventData = ['approved' => true];

        $this->workflowHandler->startWorkflow('IntegrationWhenAny', ['timerSeconds' => 30], $instanceId);
        try {
            $this->waitForStatus($instanceId, WorkflowStatus::RUNNING);
            $this->workflowHandler->raiseWorkflowEvent($instanceId, 'complete', $eventData);
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);
            $output = json_decode(
                $completed->properties['dapr.workflow.output'] ?? 'null',
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::assertSame(['winner' => 'event', 'data' => $eventData], $output);
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }
    }

    public function testWhenAnyTimerBeatsTheEvent(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));

        $this->workflowHandler->startWorkflow('IntegrationWhenAny', ['timerSeconds' => 2], $instanceId);
        try {
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);
            $output = json_decode(
                $completed->properties['dapr.workflow.output'] ?? 'null',
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::assertSame(['winner' => 'timer'], $output);
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }
    }

    public function testActivityReceivesTheTaskExecutionIdFromDaprd(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));

        $this->workflowHandler->startWorkflow('IntegrationTaskExecutionId', instanceId: $instanceId);
        try {
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);
            $output = (string) ($completed->properties['dapr.workflow.output'] ?? '');
            // A non-empty, UUID-shaped value proves that daprd stored the ID from ScheduleTaskAction
            // and forwarded it in ActivityRequest. The output is the JSON encoding of the string.
            self::assertMatchesRegularExpression(
                '/^"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}"$/',
                $output,
            );
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }
    }

    private function waitForStatus(string $instanceId, WorkflowStatus $expected): WorkflowState
    {
        $deadline = microtime(true) + 30;
        do {
            $state = $this->workflowHandler->getWorkflowState($instanceId);
            if ($state->runtimeStatus === $expected) {
                return $state;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        self::fail(
            "Workflow {$instanceId} did not reach {$expected->value}; "
            . "last status was {$state->runtimeStatus->value}.",
        );
    }
}
