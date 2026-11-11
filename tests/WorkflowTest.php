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
    public function testStartWorkflow()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(200, body: json_encode(['instanceID' => 'test-instance-123']))
            ]
        );
        $handler = $this->getNewWorkflowHandler($stack->client);

        $instanceId = $handler->startWorkflow(
            workflowName: 'OrderProcessingWorkflow',
            input: ['orderId' => 123],
            instanceId: 'test-instance-123'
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
        $stack = $this->getHttpClientStack(
            [
                new Response(200, body: json_encode(['instanceID' => 'auto-generated-id']))
            ]
        );
        $handler = $this->getNewWorkflowHandler($stack->client);

        $instanceId = $handler->startWorkflow(
            workflowName: 'SimpleWorkflow'
        );

        $this->assertSame('auto-generated-id', $instanceId);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/SimpleWorkflow/start', $request);
        $this->assertRequestQueryString('', $request);
    }

    public function testGetWorkflowState()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(200, body: json_encode([
                    'instanceID' => 'test-instance-123',
                    'workflowName' => 'OrderProcessingWorkflow',
                    'runtimeStatus' => 'RUNNING',
                    'createdAt' => '2024-01-15T10:30:00Z',
                    'lastUpdatedAt' => '2024-01-15T10:30:00Z',
                    'properties' => ['key' => 'value']
                ]))
            ]
        );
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
        $stack = $this->getHttpClientStack(
            [
                new Response(202)
            ]
        );
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->terminateWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/terminate', $request);
    }

    public function testPauseWorkflow()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(202)
            ]
        );
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->pauseWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/pause', $request);
    }

    public function testResumeWorkflow()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(202)
            ]
        );
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->resumeWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/resume', $request);
    }

    public function testPurgeWorkflow()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(202)
            ]
        );
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->purgeWorkflow('test-instance-123');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/purge', $request);
    }

    public function testRaiseWorkflowEvent()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(202)
            ]
        );
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->raiseWorkflowEvent(
            instanceId: 'test-instance-123',
            eventName: 'approval_received',
            eventData: ['approved' => true]
        );

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/workflows/dapr/test-instance-123/raiseEvent/approval_received', $request);
        $this->assertRequestBody(json_encode(['approved' => true]), $request);
    }

    public function testRaiseWorkflowEventWithoutData()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(202)
            ]
        );
        $handler = $this->getNewWorkflowHandler($stack->client);

        $handler->raiseWorkflowEvent(
            instanceId: 'test-instance-123',
            eventName: 'approval_received'
        );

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
    }

    public function testWorkflowStateImmutability()
    {
        $state = new WorkflowState(
            instanceId: 'test-123',
            workflowName: 'TestWorkflow',
            runtimeStatus: WorkflowStatus::RUNNING,
            createdAt: new \DateTimeImmutable('2024-01-15T10:30:00Z'),
            lastUpdatedAt: new \DateTimeImmutable('2024-01-15T10:30:00Z'),
            properties: ['key' => 'value']
        );

        $this->assertSame('test-123', $state->instanceId);
        $this->assertSame('TestWorkflow', $state->workflowName);
        $this->assertSame(WorkflowStatus::RUNNING, $state->runtimeStatus);
        $this->assertSame(['key' => 'value'], $state->properties);
    }

    public function testWorkerRetriesAfterFirstFailure()
    {
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker(
            logger: new \Psr\Log\NullLogger()
        );
        $worker->setHelloFailCount(1);
        $worker->setShouldStopAfterHello(true);

        $registry = new \Dapr\Workflow\Runtime\Registry();
        $worker->start($registry);

        $this->assertSame(2, $worker->getHelloCallCount());
    }

    public function testWorkerRetriesMultipleFailures()
    {
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker(
            logger: new \Psr\Log\NullLogger()
        );
        $worker->setHelloFailCount(3);
        $worker->setShouldStopAfterHello(true);

        $registry = new \Dapr\Workflow\Runtime\Registry();
        $worker->start($registry);

        $this->assertSame(4, $worker->getHelloCallCount());
    }

    public function testWorkerThrowsAfterMaxRetries()
    {
        $worker = new \Dapr\Mocks\TestableTaskHubGrpcWorker(
            logger: new \Psr\Log\NullLogger()
        );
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
            (new \Dapr\Workflow\Proto\WorkItem())
                ->setActivityRequest((new \Dapr\Workflow\Proto\ActivityRequest())->setName('Stop')->setTaskId(1))
                ->setCompletionToken('token'),
        );

        $startedAt = microtime(true);
        $worker->start($registry);

        $this->assertLessThan(5.0, microtime(true) - $startedAt, 'stop() must not wait for the item that called it.');
        $this->assertSame(0, $releasedWhenActivityFinished, 'The client must outlive the item that requested the stop.');
        $this->assertSame('"done"', $worker->getActivityResponses()[0]->getResult()->getValue());
        $this->assertSame(1, $worker->getReleaseClientCallCount());
        $this->assertSame(1, $worker->getHelloCallCount());
    }

    public function testExecutionStartedHistoryPreservesScheduledStartTimestamp(): void
    {
        $scheduledStart = new \DateTimeImmutable('2025-06-15T14:30:00+00:00');
        $timestamp = new \Google\Protobuf\Timestamp();
        $timestamp->setSeconds($scheduledStart->getTimestamp());
        $event = (new \Dapr\Workflow\Proto\HistoryEvent())->setExecutionStarted(
            (new \Dapr\Workflow\Proto\ExecutionStartedEvent())
                ->setName('ScheduledWorkflow')
                ->setScheduledStartTimestamp($timestamp),
        );

        $converted = (new \Dapr\Mocks\TestableTaskHubGrpcWorker())
            ->convertHistoryEventForTest($event);

        $this->assertEquals($scheduledStart, $converted['scheduledTime']);
    }

    public function testHistoryTimestampUsesPhpMicrosecondPrecision(): void
    {
        $timestamp = (new \Google\Protobuf\Timestamp())
            ->setSeconds(1_750_000_000)
            ->setNanos(123_456_789);
        $event = (new \Dapr\Workflow\Proto\HistoryEvent())->setTimestamp($timestamp);

        $converted = (new \Dapr\Mocks\TestableTaskHubGrpcWorker())
            ->convertHistoryEventForTest($event);

        self::assertSame('123456', $converted['timestamp']->format('u'));
    }

    public function testChildWorkflowInstanceCreatedHistoryCarriesTheChildName(): void
    {
        $event = (new \Dapr\Workflow\Proto\HistoryEvent())
            ->setEventId(3)
            ->setChildWorkflowInstanceCreated(
                (new \Dapr\Workflow\Proto\ChildWorkflowInstanceCreatedEvent())
                    ->setInstanceId('child-1')
                    ->setName('Fulfil'),
            );

        $converted = (new \Dapr\Mocks\TestableTaskHubGrpcWorker())->convertHistoryEventForTest($event);

        $this->assertSame('childWorkflowInstanceCreated', $converted['type']);
        $this->assertSame(3, $converted['taskId']);
        $this->assertSame('child-1', $converted['instanceId']);
        $this->assertSame('Fulfil', $converted['name']);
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
        $event = (new \Dapr\Workflow\Proto\HistoryEvent())->setTaskFailed(
            (new \Dapr\Workflow\Proto\TaskFailedEvent())
                ->setTaskScheduledId(4)
                ->setFailureDetails($this->nestedFailureDetails()),
        );

        $converted = (new \Dapr\Mocks\TestableTaskHubGrpcWorker())->convertHistoryEventForTest($event);

        $this->assertSame('taskFailed', $converted['type']);
        $this->assertSame(4, $converted['taskId']);
        $this->assertSame($this->expectedNestedFailureDetails(), $converted['failureDetails']);
    }

    public function testChildWorkflowFailedHistoryCarriesTheFullFailureDetails(): void
    {
        $event = (new \Dapr\Workflow\Proto\HistoryEvent())->setChildWorkflowInstanceFailed(
            (new \Dapr\Workflow\Proto\ChildWorkflowInstanceFailedEvent())
                ->setTaskScheduledId(5)
                ->setFailureDetails($this->nestedFailureDetails()),
        );

        $converted = (new \Dapr\Mocks\TestableTaskHubGrpcWorker())->convertHistoryEventForTest($event);

        $this->assertSame('childWorkflowInstanceFailed', $converted['type']);
        $this->assertSame(5, $converted['taskId']);
        $this->assertSame($this->expectedNestedFailureDetails(), $converted['failureDetails']);
    }

    public function testFailureDetailsWithoutOptionalFieldsMapToDefaults(): void
    {
        $event = (new \Dapr\Workflow\Proto\HistoryEvent())->setTaskFailed(
            (new \Dapr\Workflow\Proto\TaskFailedEvent())
                ->setTaskScheduledId(1)
                ->setFailureDetails(
                    (new \Dapr\Workflow\Proto\TaskFailureDetails())->setErrorType('E')->setErrorMessage('m'),
                ),
        );

        $converted = (new \Dapr\Mocks\TestableTaskHubGrpcWorker())->convertHistoryEventForTest($event);

        $this->assertSame(
            ['errorType' => 'E', 'errorMessage' => 'm', 'stackTrace' => null, 'isNonRetriable' => false, 'innerFailure' => null],
            $converted['failureDetails'],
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
        $request = (new \Dapr\Workflow\Proto\WorkflowRequest())
            ->setInstanceId('checkout-1')
            ->setPastEvents([
                (new \Dapr\Workflow\Proto\HistoryEvent())->setExecutionStarted(
                    (new \Dapr\Workflow\Proto\ExecutionStartedEvent())->setName('Checkout'),
                ),
                (new \Dapr\Workflow\Proto\HistoryEvent())
                    ->setEventId(1)
                    ->setTaskScheduled((new \Dapr\Workflow\Proto\TaskScheduledEvent())->setName('Charge')),
            ])
            ->setNewEvents([
                (new \Dapr\Workflow\Proto\HistoryEvent())->setTaskFailed(
                    (new \Dapr\Workflow\Proto\TaskFailedEvent())
                        ->setTaskScheduledId(1)
                        ->setFailureDetails($this->nestedFailureDetails()),
                ),
            ]);

        $worker->processWorkItemForTest(
            (new \Dapr\Workflow\Proto\WorkItem())->setWorkflowRequest($request)->setCompletionToken('token'),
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
        return (new \Dapr\Workflow\Proto\TaskFailureDetails())
            ->setErrorType('App\\Declined')
            ->setErrorMessage('card declined')
            ->setStackTraceUnwrapped('#0 Charge.php')
            ->setIsNonRetriable(true)
            ->setInnerFailure(
                (new \Dapr\Workflow\Proto\TaskFailureDetails())
                    ->setErrorType('Gateway')
                    ->setErrorMessage('refused')
                    ->setInnerFailure(
                        (new \Dapr\Workflow\Proto\TaskFailureDetails())->setErrorType('Socket')->setErrorMessage('reset'),
                    ),
            );
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedNestedFailureDetails(): array
    {
        return [
            'errorType' => 'App\\Declined',
            'errorMessage' => 'card declined',
            'stackTrace' => '#0 Charge.php',
            'isNonRetriable' => true,
            'innerFailure' => [
                'errorType' => 'Gateway',
                'errorMessage' => 'refused',
                'stackTrace' => null,
                'isNonRetriable' => false,
                'innerFailure' => [
                    'errorType' => 'Socket',
                    'errorMessage' => 'reset',
                    'stackTrace' => null,
                    'isNonRetriable' => false,
                    'innerFailure' => null,
                ],
            ],
        ];
    }

    private function checkoutWorkItem(int $timerAtSequenceId): \Dapr\Workflow\Proto\WorkItem
    {
        $request = (new \Dapr\Workflow\Proto\WorkflowRequest())
            ->setInstanceId('checkout-1')
            ->setPastEvents([
                (new \Dapr\Workflow\Proto\HistoryEvent())->setExecutionStarted(
                    (new \Dapr\Workflow\Proto\ExecutionStartedEvent())->setName('Checkout'),
                ),
                (new \Dapr\Workflow\Proto\HistoryEvent())
                    ->setEventId($timerAtSequenceId)
                    ->setTimerCreated(new \Dapr\Workflow\Proto\TimerCreatedEvent()),
            ]);

        return (new \Dapr\Workflow\Proto\WorkItem())->setWorkflowRequest($request)->setCompletionToken('token');
    }

    /**
     * Assert the worker sent exactly one response holding exactly one action, a FAILED completion.
     */
    private function singleFailedCompletion(
        \Dapr\Mocks\TestableTaskHubGrpcWorker $worker,
    ): \Dapr\Workflow\Proto\CompleteWorkflowAction {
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
}
