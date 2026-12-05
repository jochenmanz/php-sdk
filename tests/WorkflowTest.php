<?php

use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

/**
 * Class WorkflowTest
 */
class WorkflowTest extends DaprTests
{
    public function testGetWorkflowStateReadsStalledInstances(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '{"instanceID":"wf-9","runtimeStatus":"STALLED","createdAt":"2025-01-01T00:00:00Z","lastUpdatedAt":"2025-01-01T00:00:01Z"}'),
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

    public static function retryCounts(): iterable
    {
        yield [1, 2];
        yield [3, 4];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retryCounts')]
    public function testWorkerRetriesFailures(int $failures, int $attempts): void
    {
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker(logger: new \Psr\Log\NullLogger());
        $worker->setHelloFailCount($failures);
        $worker->setShouldStopAfterHello(true);

        $registry = new \Dapr\Workflow\Runtime\Registry();
        $worker->start($registry);

        $this->assertSame($attempts, $worker->getHelloCallCount());
    }

    public function testWorkerThrowsAfterMaxRetries()
    {
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker(logger: new \Psr\Log\NullLogger());
        $worker->setHelloFailCount(5);

        $registry = new \Dapr\Workflow\Runtime\Registry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Simulated hello failure #5');
        $worker->start($registry);
    }

    public function testWorkerReleasesItsClientOnceWhenStartFails()
    {
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker();
        $worker->setHelloFailCount(5);

        try {
            $worker->start(new \Dapr\Workflow\Runtime\Registry());
            $this->fail('start() must give up after repeated failures.');
        } catch (\RuntimeException) {
            $this->assertSame(1, $worker->getReleaseClientCallCount());
        }
    }

    public function testStopRequestedByAnActivityLetsItReportThenEndsStartWithoutWaiting()
    {
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker();
        $registry = new \Dapr\Workflow\Runtime\Registry();
        $releasedWhenActivityFinished = null;
        $registry->addNamedActivity('Stop', static function () use ($worker, &$releasedWhenActivityFinished): string {
            $worker->stop();
            $releasedWhenActivityFinished = $worker->getReleaseClientCallCount();

            return 'done';
        });
        $worker->queueWorkItem(
            new \Dapr\Workflow\Proto\WorkItem()
                ->setActivityRequest(
                    new \Dapr\Workflow\Proto\ActivityRequest()
                        ->setName('Stop')
                        ->setTaskId(1),
                )
                ->setCompletionToken('token'),
        );

        $startedAt = microtime(true);
        $worker->start($registry);

        $this->assertLessThan(5.0, microtime(true) - $startedAt, 'stop() must not wait for the item that called it.');
        $this->assertSame(
            0,
            $releasedWhenActivityFinished,
            'The client must outlive the item that requested the stop.',
        );
        $this->assertSame('"done"', $worker->getActivityResponses()[0]->getResult()->getValue());
        $this->assertSame(1, $worker->getReleaseClientCallCount());
        $this->assertSame(1, $worker->getHelloCallCount());
    }

    public function testExecutionStartedHistoryPreservesScheduledStartTimestamp(): void
    {
        $scheduledStart = new \DateTimeImmutable('2025-06-15T14:30:00+00:00');
        $timestamp = new \Google\Protobuf\Timestamp();
        $timestamp->setSeconds($scheduledStart->getTimestamp());
        $event = new \Dapr\Workflow\Proto\HistoryEvent()->setExecutionStarted(
            new \Dapr\Workflow\Proto\ExecutionStartedEvent()
                ->setName('ScheduledWorkflow')
                ->setScheduledStartTimestamp($timestamp),
        );

        $converted = \Dapr\Workflow\Runtime\HistoryEventMapper::map($event);

        $this->assertInstanceOf(\Dapr\Workflow\Runtime\History\ExecutionStarted::class, $converted->data);
        $this->assertEquals($scheduledStart, $converted->data->scheduledTime);
    }

    public function testHistoryTimestampUsesPhpMicrosecondPrecision(): void
    {
        $timestamp = new \Google\Protobuf\Timestamp()
            ->setSeconds(1_750_000_000)
            ->setNanos(123_456_789);
        $event = new \Dapr\Workflow\Proto\HistoryEvent()->setTimestamp($timestamp);

        $converted = \Dapr\Workflow\Runtime\HistoryEventMapper::map($event);

        self::assertSame('123456', $converted->timestamp->format('u'));
    }

    public function testChildWorkflowInstanceCreatedHistoryCarriesTheChildName(): void
    {
        $event = new \Dapr\Workflow\Proto\HistoryEvent()
            ->setEventId(3)
            ->setChildWorkflowInstanceCreated(
                new \Dapr\Workflow\Proto\ChildWorkflowInstanceCreatedEvent()
                    ->setInstanceId('child-1')
                    ->setName('Fulfil'),
            );

        $converted = \Dapr\Workflow\Runtime\HistoryEventMapper::map($event);

        $this->assertEquals(new \Dapr\Workflow\Runtime\History\ChildWorkflowCreated(3, 'Fulfil'), $converted->data);
    }

    public function testReplayMismatchFailsTheOrchestrationWithTheMismatchErrorType(): void
    {
        $registry = new \Dapr\Workflow\Runtime\Registry();
        $registry->addNamedOrchestrator('Checkout', static function (\Dapr\Workflow\Runtime\WorkflowContext $ctx) {
            yield $ctx->callActivity('Charge');
        });
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker();

        // The history recorded a timer at sequence ID 1; the code now calls an activity first.
        $worker->processWorkItemForTest($this->checkoutWorkItem(timerAtSequenceId: 1), $registry);

        $complete = $this->singleFailedCompletion($worker);
        $this->assertSame(
            \Dapr\Workflow\Runtime\NonDeterministicWorkflowException::class,
            $complete->getFailureDetails()->getErrorType(),
        );
        $this->assertStringContainsString('sequence ID 1', $complete->getFailureDetails()->getErrorMessage());
    }

    public function testReplayMismatchMidTurnDropsTheActionsAlreadyEmittedInThatTurn(): void
    {
        $registry = new \Dapr\Workflow\Runtime\Registry();
        $registry->addNamedOrchestrator('Checkout', static function (\Dapr\Workflow\Runtime\WorkflowContext $ctx) {
            $ctx->setCustomStatus('reserving');
            $ctx->callActivity('Reserve');
            // Sequence ID 2 is a timer in history: the mismatch is thrown after Reserve was queued.
            yield $ctx->callActivity('Charge');
        });
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->checkoutWorkItem(timerAtSequenceId: 2), $registry);

        $complete = $this->singleFailedCompletion($worker);
        $this->assertSame(
            \Dapr\Workflow\Runtime\NonDeterministicWorkflowException::class,
            $complete->getFailureDetails()->getErrorType(),
        );
        $this->assertNull($worker->getWorkflowResponses()[0]->getCustomStatus());
    }

    public function testTaskFailedHistoryCarriesTheFullFailureDetails(): void
    {
        $event = new \Dapr\Workflow\Proto\HistoryEvent()->setTaskFailed(
            new \Dapr\Workflow\Proto\TaskFailedEvent()
                ->setTaskScheduledId(4)
                ->setFailureDetails($this->nestedFailureDetails()),
        );

        $converted = \Dapr\Workflow\Runtime\HistoryEventMapper::map($event);

        $this->assertEquals(
            new \Dapr\Workflow\Runtime\History\Failed(4, $this->expectedNestedFailureDetails()),
            $converted->data,
        );
    }

    public function testChildWorkflowFailedHistoryCarriesTheFullFailureDetails(): void
    {
        $event = new \Dapr\Workflow\Proto\HistoryEvent()->setChildWorkflowInstanceFailed(
            new \Dapr\Workflow\Proto\ChildWorkflowInstanceFailedEvent()
                ->setTaskScheduledId(5)
                ->setFailureDetails($this->nestedFailureDetails()),
        );

        $converted = \Dapr\Workflow\Runtime\HistoryEventMapper::map($event);

        $this->assertEquals(
            new \Dapr\Workflow\Runtime\History\Failed(5, $this->expectedNestedFailureDetails()),
            $converted->data,
        );
    }

    public function testFailureDetailsWithoutOptionalFieldsMapToDefaults(): void
    {
        $event = new \Dapr\Workflow\Proto\HistoryEvent()->setTaskFailed(
            new \Dapr\Workflow\Proto\TaskFailedEvent()
                ->setTaskScheduledId(1)
                ->setFailureDetails(
                    new \Dapr\Workflow\Proto\TaskFailureDetails()
                        ->setErrorType('E')
                        ->setErrorMessage('m'),
                ),
        );

        $converted = \Dapr\Workflow\Runtime\HistoryEventMapper::map($event);

        $this->assertEquals(
            new \Dapr\Workflow\Runtime\History\Failed(1, new \Dapr\Workflow\Runtime\FailureDetails('E', 'm')),
            $converted->data,
        );
    }

    public function testFailedActivityReachesTheOrchestratorAsATypedExceptionThroughTheWorker(): void
    {
        $registry = new \Dapr\Workflow\Runtime\Registry();
        $registry->addNamedOrchestrator('Checkout', static function (\Dapr\Workflow\Runtime\WorkflowContext $ctx) {
            try {
                yield $ctx->callActivity('Charge');
            } catch (\Dapr\Workflow\Runtime\TaskFailedException $e) {
                return [$e->taskName, $e->errorType, $e->stackTrace, $e->isNonRetriable, $e->innerFailure?->errorType];
            }
        });
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker();
        $request = new \Dapr\Workflow\Proto\WorkflowRequest()
            ->setInstanceId('checkout-1')
            ->setPastEvents([
                new \Dapr\Workflow\Proto\HistoryEvent()->setExecutionStarted(new \Dapr\Workflow\Proto\ExecutionStartedEvent()->setName(
                    'Checkout',
                )),
                new \Dapr\Workflow\Proto\HistoryEvent()
                    ->setEventId(1)
                    ->setTaskScheduled(new \Dapr\Workflow\Proto\TaskScheduledEvent()->setName('Charge')),
            ])
            ->setNewEvents([
                new \Dapr\Workflow\Proto\HistoryEvent()->setTaskFailed(
                    new \Dapr\Workflow\Proto\TaskFailedEvent()
                        ->setTaskScheduledId(1)
                        ->setFailureDetails($this->nestedFailureDetails()),
                ),
            ]);

        $worker->processWorkItemForTest(
            new \Dapr\Workflow\Proto\WorkItem()
                ->setWorkflowRequest($request)
                ->setCompletionToken('token'),
            $registry,
        );

        $actions = $worker->getWorkflowResponses()[0]->getActions();
        $this->assertCount(1, $actions);
        $this->assertSame(
            ['Charge', 'App\\Declined', '#0 Charge.php', true, 'Gateway'],
            json_decode($actions[0]->getCompleteWorkflow()->getResult()->getValue(), true),
        );
    }

    private function nestedFailureDetails(): \Dapr\Workflow\Proto\TaskFailureDetails
    {
        return new \Dapr\Workflow\Proto\TaskFailureDetails()
            ->setErrorType('App\\Declined')
            ->setErrorMessage('card declined')
            ->setStackTraceUnwrapped('#0 Charge.php')
            ->setIsNonRetriable(true)
            ->setInnerFailure(
                new \Dapr\Workflow\Proto\TaskFailureDetails()
                    ->setErrorType('Gateway')
                    ->setErrorMessage('refused')
                    ->setInnerFailure(
                        new \Dapr\Workflow\Proto\TaskFailureDetails()
                            ->setErrorType('Socket')
                            ->setErrorMessage('reset'),
                    ),
            );
    }

    private function expectedNestedFailureDetails(): \Dapr\Workflow\Runtime\FailureDetails
    {
        return new \Dapr\Workflow\Runtime\FailureDetails(
            errorType: 'App\\Declined',
            errorMessage: 'card declined',
            stackTrace: '#0 Charge.php',
            isNonRetriable: true,
            innerFailure: new \Dapr\Workflow\Runtime\FailureDetails(
                errorType: 'Gateway',
                errorMessage: 'refused',
                innerFailure: new \Dapr\Workflow\Runtime\FailureDetails(errorType: 'Socket', errorMessage: 'reset'),
            ),
        );
    }

    private function checkoutWorkItem(int $timerAtSequenceId): \Dapr\Workflow\Proto\WorkItem
    {
        $request = new \Dapr\Workflow\Proto\WorkflowRequest()
            ->setInstanceId('checkout-1')
            ->setPastEvents([
                new \Dapr\Workflow\Proto\HistoryEvent()->setExecutionStarted(new \Dapr\Workflow\Proto\ExecutionStartedEvent()->setName(
                    'Checkout',
                )),
                new \Dapr\Workflow\Proto\HistoryEvent()
                    ->setEventId($timerAtSequenceId)
                    ->setTimerCreated(new \Dapr\Workflow\Proto\TimerCreatedEvent()),
            ]);

        return new \Dapr\Workflow\Proto\WorkItem()
            ->setWorkflowRequest($request)
            ->setCompletionToken('token');
    }

    /**
     * Assert the worker sent exactly one response holding exactly one action, a FAILED completion.
     */
    private function singleFailedCompletion(\Dapr\Mocks\TestableTaskHubGrpcWorker $worker): \Dapr\Workflow\Proto\CompleteWorkflowAction
    {
        $responses = $worker->getWorkflowResponses();
        $this->assertCount(1, $responses);
        $this->assertSame('token', $responses[0]->getCompletionToken());
        $this->assertCount(1, $responses[0]->getActions());

        $action = $responses[0]->getActions()[0];
        $this->assertTrue($action->hasCompleteWorkflow());
        $complete = $action->getCompleteWorkflow();
        $this->assertSame(
            \Dapr\Workflow\Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED,
            $complete->getWorkflowStatus(),
        );

        return $complete;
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
