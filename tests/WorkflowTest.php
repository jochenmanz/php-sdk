<?php

use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class WorkflowTest extends DaprTests
{
    #[\PHPUnit\Framework\Attributes\TestWith(['STALLED'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['UNKNOWN'])]
    public function testGetWorkflowStateReadsStalledInstances(string $status): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '{"instanceID":"wf-9","runtimeStatus":"' . $status . '","createdAt":"2025-01-01T00:00:00Z","lastUpdatedAt":"2025-01-01T00:00:01Z"}'),
        ]);

        $state = $this->getNewWorkflowHandler($stack->client)->getWorkflowState('wf-9');
        self::assertSame(WorkflowStatus::STALLED, $state->runtimeStatus);
        self::assertFalse($state->runtimeStatus->isTerminal());
    }

    public function testGetWorkflowStateNamesUnknownStatus(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '{"instanceID":"wf-9","runtimeStatus":"HIBERNATING"}'),
        ]);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $this->expectExceptionMessage('HIBERNATING');
        $this->getNewWorkflowHandler($stack->client)->getWorkflowState('wf-9');
    }

    public function testStartWorkflow()
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['instanceID' => 'test-instance-123'])),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $instanceId = $handler->scheduleNewWorkflow(
            workflowName: 'OrderProcessingWorkflow',
            input: ['orderId' => 123],
            instanceId: 'test-instance-123',
        );

        $this->assertSame('test-instance-123', $instanceId);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/OrderProcessingWorkflow/start', $request);
        $this->assertRequestQueryString('instanceID=test-instance-123', $request);
        $this->assertRequestBody(json_encode(['orderId' => 123]), $request);
    }

    public function testStartWorkflowWithoutInput()
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['instanceID' => 'auto-generated-id'])),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $instanceId = $handler->scheduleNewWorkflow(workflowName: 'SimpleWorkflow');

        $this->assertSame('auto-generated-id', $instanceId);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/SimpleWorkflow/start', $request);
        $this->assertRequestQueryString('', $request);
    }

    public function testGetWorkflowState()
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'instanceID' => 'test-instance-123',
                'workflowName' => 'OrderProcessingWorkflow',
                'runtimeStatus' => 'RUNNING',
                'createdAt' => '2024-01-15T10:30:00Z',
                'lastUpdatedAt' => '2024-01-15T10:30:00Z',
                'properties' => ['key' => 'value'],
            ])),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $state = $handler->getWorkflowState('test-instance-123');

        $this->assertInstanceOf(WorkflowState::class, $state);
        $this->assertSame('test-instance-123', $state->instanceId);
        $this->assertSame('OrderProcessingWorkflow', $state->workflowName);
        $this->assertSame(WorkflowStatus::RUNNING, $state->runtimeStatus);
        $this->assertSame(['key' => 'value'], $state->properties);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123', $request);
    }

    public function testTerminateWorkflow()
    {
        $stack = $this->getHttpClientStack([
            new Response(202),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->terminateWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/terminate', $request);
    }

    public function testPauseWorkflow()
    {
        $stack = $this->getHttpClientStack([
            new Response(202),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->suspendWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/pause', $request);
    }

    public function testResumeWorkflow()
    {
        $stack = $this->getHttpClientStack([
            new Response(202),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->resumeWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/resume', $request);
    }

    public function testPurgeWorkflow()
    {
        $stack = $this->getHttpClientStack([
            new Response(202),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->purgeWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/purge', $request);
    }

    public function testRaiseWorkflowEvent()
    {
        $stack = $this->getHttpClientStack([
            new Response(202),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->raiseEvent(instanceId: 'test-instance-123', eventName: 'approval_received', eventData: [
            'approved' => true,
        ]);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/raiseEvent/approval_received', $request);
        $this->assertRequestBody(json_encode(['approved' => true]), $request);
    }

    public function testRaiseWorkflowEventWithoutData()
    {
        $stack = $this->getHttpClientStack([
            new Response(202),
        ]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->raiseEvent(instanceId: 'test-instance-123', eventName: 'approval_received');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/raiseEvent/approval_received', $request);
    }

    public function testWorkflowStatusEnum()
    {
        $this->assertSame('RUNNING', WorkflowStatus::RUNNING->value);
        $this->assertSame('COMPLETED', WorkflowStatus::COMPLETED->value);
        $this->assertSame('CONTINUED_AS_NEW', WorkflowStatus::CONTINUED_AS_NEW->value);
        $this->assertSame('FAILED', WorkflowStatus::FAILED->value);
        $this->assertSame('CANCELED', WorkflowStatus::CANCELED->value);
        $this->assertSame('TERMINATED', WorkflowStatus::TERMINATED->value);
        $this->assertSame('PENDING', WorkflowStatus::PENDING->value);
        $this->assertSame('SUSPENDED', WorkflowStatus::SUSPENDED->value);

        $this->assertSame(WorkflowStatus::RUNNING, WorkflowStatus::from('RUNNING'));
        $this->assertSame(WorkflowStatus::COMPLETED, WorkflowStatus::from('COMPLETED'));
        foreach ([WorkflowStatus::COMPLETED, WorkflowStatus::FAILED, WorkflowStatus::CANCELED, WorkflowStatus::TERMINATED] as $status) {
            self::assertTrue($status->isTerminal(), $status->value);
        }
        foreach ([WorkflowStatus::RUNNING, WorkflowStatus::PENDING, WorkflowStatus::SUSPENDED, WorkflowStatus::CONTINUED_AS_NEW] as $status) {
            self::assertFalse($status->isTerminal(), $status->value);
        }
    }

    private static function stateResponse(string $status, array $properties = []): \GuzzleHttp\Psr7\Response
    {
        return new \GuzzleHttp\Psr7\Response(200, body: json_encode([
            'instanceID' => 'wf-1',
            'workflowName' => 'Order',
            'runtimeStatus' => $status,
            'createdAt' => '2026-01-01T00:00:00Z',
            'lastUpdatedAt' => '2026-01-01T00:00:01Z',
            'properties' => (object) $properties,
        ]));
    }
    public function testWaitForWorkflowCompletionPollsUntilTheInstanceFinishes(): void
    {
        $stack = $this->getHttpClientStack([
            self::stateResponse('PENDING'),
            self::stateResponse('RUNNING'),
            self::stateResponse('COMPLETED', ['dapr.workflow.output' => '{"total":42}', 'dapr.workflow.input' => '"in"']),
        ]);

        $state = $this->getNewWorkflowHandler($stack->client)->waitForWorkflowCompletion('wf-1', pollIntervalMs: 0);

        self::assertSame(\Dapr\Workflow\WorkflowStatus::COMPLETED, $state->runtimeStatus);
        self::assertSame(['total' => 42], $state->getOutput());
        self::assertSame('in', $state->getInput());
        self::assertNull($state->getFailureMessage());
        self::assertCount(3, $stack->history);
    }

    public function testWaitForWorkflowStartReturnsOnceTheInstanceLeftPending(): void
    {
        $stack = $this->getHttpClientStack([self::stateResponse('PENDING'), self::stateResponse('RUNNING')]);

        $state = $this->getNewWorkflowHandler($stack->client)->waitForWorkflowStart('wf-1', pollIntervalMs: 0);

        self::assertSame(\Dapr\Workflow\WorkflowStatus::RUNNING, $state->runtimeStatus);
    }

    public function testAWaitNeverSleepsPastItsDeadline(): void
    {
        $stack = $this->getHttpClientStack([self::stateResponse('PENDING'), self::stateResponse('PENDING')]);
        $started = hrtime(true);

        try {
            $this->getNewWorkflowHandler($stack->client)->waitForWorkflowStart(
                'wf-1',
                timeoutSeconds: 0.01,
                pollIntervalMs: 2000,
            );
            self::fail('The instance never left PENDING');
        } catch (\Dapr\Exceptions\WaitTimedOut) {
        }

        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9, '2 s poll interval should be capped at the deadline');
    }

    public function testAnExplicitInstanceIdMustBeAValidIdentifier(): void
    {
        $stack = $this->getHttpClientStack([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->getNewWorkflowHandler($stack->client)->scheduleNewWorkflow('wf', instanceId: '..');
    }

    public function testAnInfiniteTimeoutWaitsUntilTheInstanceFinishes(): void
    {
        $stack = $this->getHttpClientStack([
            self::stateResponse('RUNNING'),
            self::stateResponse('RUNNING'),
            self::stateResponse('COMPLETED'),
        ]);

        $state = $this->getNewWorkflowHandler($stack->client)->waitForWorkflowCompletion(
            'wf-1',
            timeoutSeconds: INF,
            pollIntervalMs: 0,
        );

        self::assertSame(\Dapr\Workflow\WorkflowStatus::COMPLETED, $state->runtimeStatus);
        $this->expectException(\InvalidArgumentException::class);
        $this->getNewWorkflowHandler($stack->client)->waitForWorkflowStart('wf-1', timeoutSeconds: NAN);
    }

    public function testAWorkflowOutputThatIsNotJsonIsAMalformedResponse(): void
    {
        $stack = $this->getHttpClientStack([self::stateResponse('COMPLETED', ['dapr.workflow.output' => 'not json'])]);
        $state = $this->getNewWorkflowHandler($stack->client)->getWorkflowState('wf-1');

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        $state->getOutput();
    }

    public function testAFailedWorkflowReportsItsFailure(): void
    {
        $stack = $this->getHttpClientStack([self::stateResponse('FAILED', [
            'dapr.workflow.failure.error_type' => 'TaskFailedException',
            'dapr.workflow.failure.error_message' => 'card declined',
        ])]);

        $state = $this->getNewWorkflowHandler($stack->client)->waitForWorkflowCompletion('wf-1');

        self::assertSame('TaskFailedException: card declined', $state->getFailureMessage());
        self::assertNull($state->getOutput());
    }

    public function testWaitingPastTheTimeoutThrows(): void
    {
        $stack = $this->getHttpClientStack([self::stateResponse('RUNNING'), self::stateResponse('RUNNING')]);

        $this->expectException(\Dapr\Exceptions\WaitTimedOut::class);
        $this->expectExceptionMessage("Workflow 'wf-1' did not complete within 0s; it is RUNNING");
        $this->getNewWorkflowHandler($stack->client)->waitForWorkflowCompletion('wf-1', timeoutSeconds: 0, pollIntervalMs: 0);
    }
}
