<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Workflow\WorkflowClient;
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

        $this->workflowHandler = new WorkflowHandler(new \Dapr\Client\Transport\GuzzleTransport($this->daprHttpClient));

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
        $this->workflowHandler->scheduleNewWorkflow('IntegrationWaitForEvent', instanceId: $instanceId);
        try {
            $this->waitForStatus($instanceId, WorkflowStatus::RUNNING);

            $this->workflowHandler->suspendWorkflow($instanceId);
            $this->waitForStatus($instanceId, WorkflowStatus::SUSPENDED);

            $this->workflowHandler->resumeWorkflow($instanceId);
            $this->waitForStatus($instanceId, WorkflowStatus::RUNNING);

            $eventData = ['approved' => true, 'source' => 'integration-test'];
            $this->workflowHandler->raiseEvent($instanceId, 'complete', $eventData);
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
        $this->workflowHandler->scheduleNewWorkflow('IntegrationWaitForEvent', instanceId: $terminatedId);
        try {
            $this->waitForStatus($terminatedId, WorkflowStatus::RUNNING);
            $this->workflowHandler->terminateWorkflow($terminatedId);
            $this->waitForStatus($terminatedId, WorkflowStatus::TERMINATED);
        } finally {
            $this->workflowHandler->purgeWorkflow($terminatedId);
        }
    }

    public function testManagementHistoryPaginationAndRerunUseTheLiveSidecar(): void
    {
        $management = WorkflowClient::fromEnvironment(30.0);
        $prefix = 'management-' . bin2hex(random_bytes(8));
        $source = $prefix . '-source';
        $fork = $prefix . '-fork';
        $instances = [];
        try {
            $this->workflowHandler->scheduleNewWorkflow('IntegrationManagement', 2, $source);
            $instances[] = $source;
            self::assertSame(4, $this->waitForStatus($source, WorkflowStatus::COMPLETED)->getOutput());
            $history = $management->getWorkflowHistory($source);
            self::assertSame($source, $history->instanceId);
            $tasks = array_values(array_filter(
                $history->events,
                static fn($event): bool => $event->type === 'taskScheduled',
            ));
            self::assertCount(1, $tasks);
            self::assertSame('IntegrationDouble', $tasks[0]->data['name']);
            self::assertNotNull($tasks[0]->timestamp);

            $rerun = $management->rerunWorkflow($source, $tasks[0]->eventId, $fork, 7, true);
            $instances[] = $rerun->newInstanceId;
            self::assertSame($fork, $rerun->newInstanceId);
            self::assertSame(14, $this->waitForStatus($fork, WorkflowStatus::COMPLETED)->getOutput());
            self::assertSame(4, $this->workflowHandler->getWorkflowState($source)->getOutput());

            $ids = [];
            $token = null;
            $finished = false;
            // A bounded scan catches repeated tokens without allowing a broken pagination response to hang CI.
            for ($page = 0; $page < 10; $page++) {
                $result = $management->listWorkflowInstances(1, $token, $prefix);
                self::assertLessThanOrEqual(1, count($result->instanceIds));
                foreach ($result->instanceIds as $id) {
                    self::assertStringStartsWith($prefix, $id);
                    self::assertNotContains($id, $ids);
                    $ids[] = $id;
                }
                $token = $result->continuationToken;
                if ($token === null) {
                    $finished = true;
                    break;
                }
            }
            self::assertTrue($finished, 'The workflow listing did not finish within ten pages.');
            self::assertEqualsCanonicalizing([$source, $fork], $ids);
            self::assertNotEmpty($management->getWorkflowHistoryAsync($fork)->wait()->events);
        } finally {
            foreach (array_unique($instances) as $id) {
                $state = $this->workflowHandler->getWorkflowState($id);
                if (!$state->runtimeStatus->isTerminal()) {
                    $this->workflowHandler->terminateWorkflow($id);
                    $this->waitForStatus($id, WorkflowStatus::TERMINATED);
                }
                $this->workflowHandler->purgeWorkflow($id);
            }
        }
    }

    public function testChildWorkflowLifecycle(): void
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));
        $input = ['value' => 'child-workflow'];

        $this->workflowHandler->scheduleNewWorkflow('IntegrationParent', $input, $instanceId);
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

        $this->workflowHandler->scheduleNewWorkflow('IntegrationWaitWithTimeout', instanceId: $instanceId);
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

        $this->workflowHandler->scheduleNewWorkflow('IntegrationWaitWithEventTimeout', instanceId: $instanceId);
        try {
            $this->waitForStatus($instanceId, WorkflowStatus::RUNNING);
            $this->workflowHandler->raiseEvent($instanceId, 'complete', $eventData);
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

        $this->workflowHandler->scheduleNewWorkflow(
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

        $this->workflowHandler->scheduleNewWorkflow('IntegrationWhenAny', ['timerSeconds' => 30], $instanceId);
        try {
            $this->waitForStatus($instanceId, WorkflowStatus::RUNNING);
            $this->workflowHandler->raiseEvent($instanceId, 'complete', $eventData);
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

        $this->workflowHandler->scheduleNewWorkflow('IntegrationWhenAny', ['timerSeconds' => 2], $instanceId);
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

        $this->workflowHandler->scheduleNewWorkflow('IntegrationTaskExecutionId', instanceId: $instanceId);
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

    public function testRetriedActivityExecutesEveryAttemptUnderOneTaskExecutionId(): void
    {
        // Fails on attempts 1 and 2. The worker counts executions per task execution ID, so the count of 3 proves that
        // daprd ran each attempt, that none was served from its in-flight cache, and that the ID stayed the same.
        $output = $this->runRetryWorkflow(['activity' => 'IntegrationFlaky', 'failUntil' => 2, 'maxAttempts' => 5]);

        self::assertMatchesRegularExpression(
            '/^\{"result":\{"attempts":3,"taskExecutionId":"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}"\}\}$/',
            $output,
        );
    }

    public function testExhaustedRetryDeliversTheLastAttemptsFailure(): void
    {
        // The message carries the execution count of the failing attempt: "attempt 2" means exactly two executions.
        $output = $this->runRetryWorkflow(['activity' => 'IntegrationFlaky', 'failUntil' => 99, 'maxAttempts' => 2]);

        self::assertJsonStringEqualsJsonString(
            '{"failed":{"errorType":"RuntimeException","errorMessage":"attempt 2","isNonRetriable":false}}',
            $output,
        );
    }

    public function testNonRetriableActivityRunsOnceUnderAFiveAttemptPolicy(): void
    {
        // "attempt 1" means one execution; daprd must deliver isNonRetriable back for the policy to stop.
        $output = $this->runRetryWorkflow(['activity' => 'IntegrationNonRetriable', 'maxAttempts' => 5]);

        self::assertJsonStringEqualsJsonString(
            '{"failed":{"errorType":"Dapr\\\\Workflow\\\\Runtime\\\\NonRetriableException",'
            . '"errorMessage":"attempt 1","isNonRetriable":true}}',
            $output,
        );
    }

    public function testFailedChildWorkflowIsRetriedAsANewInstance(): void
    {
        // The activity inside the child fails on its first execution per token. The result 2 means the second child
        // attempt ran it again and succeeded, so daprd accepted the retry timer and a fresh child instance (generated
        // IDs only: an explicit ID reused across attempts is not covered here).
        $instanceId = 'integration-' . bin2hex(random_bytes(8));
        $input = ['token' => $instanceId];

        $this->workflowHandler->scheduleNewWorkflow('IntegrationChildRetry', $input, $instanceId);
        try {
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);

            self::assertJsonStringEqualsJsonString(
                '{"result":2}',
                (string) $completed->properties['dapr.workflow.output'],
            );
        } finally {
            $this->workflowHandler->purgeWorkflow($instanceId);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return string The workflow output, as JSON
     */
    private function runRetryWorkflow(array $input): string
    {
        $instanceId = 'integration-' . bin2hex(random_bytes(8));

        $this->workflowHandler->scheduleNewWorkflow('IntegrationRetry', $input, $instanceId);
        try {
            $completed = $this->waitForStatus($instanceId, WorkflowStatus::COMPLETED);

            return (string) $completed->properties['dapr.workflow.output'];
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
