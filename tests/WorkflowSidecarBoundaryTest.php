<?php

declare(strict_types=1);

use Dapr\Mocks\TestableTaskHubGrpcWorker;
use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\Action\CompleteOrchestration;
use Dapr\Workflow\Runtime\Action\ContinueAsNew;
use Dapr\Workflow\Runtime\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflow;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateEventTimeout;
use Dapr\Workflow\Runtime\Action\CreateTimer;
use Dapr\Workflow\Runtime\Action\FailOrchestration;
use Dapr\Workflow\Runtime\Action\OrchestrationAction;
use Dapr\Workflow\Runtime\Action\ScheduleTask;
use Dapr\Workflow\Runtime\Action\TerminateOrchestration;
use Dapr\Workflow\Runtime\FailureDetails;
use Dapr\Workflow\Runtime\History\Completed;
use Dapr\Workflow\Runtime\History\EventRaised;
use Dapr\Workflow\Runtime\History\ExecutionResumed;
use Dapr\Workflow\Runtime\History\ExecutionSuspended;
use Dapr\Workflow\Runtime\History\ExecutionTerminated;
use Dapr\Workflow\Runtime\History\Failed;
use Dapr\Workflow\Runtime\History\TimerCreated;
use Dapr\Workflow\Runtime\History\Unrecognized;
use Dapr\Workflow\Runtime\History\WorkflowStarted;
use Dapr\Workflow\Runtime\HistoryEventMapper;
use Dapr\Workflow\Runtime\InvalidSidecarMessageException;
use Dapr\Workflow\Runtime\JsonPayload;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\TaskHubGrpcWorker;
use Dapr\Workflow\Runtime\WorkflowActionMapper;
use PHPUnit\Framework\TestCase;

/**
 * The typed boundary between the worker and the generated protobuf messages: what it reads from the
 * sidecar, what it builds for it, and how it reacts to a message the sidecar never sends.
 */
// @mago-expect lint:too-many-methods — one test per rule of the boundary
class WorkflowSidecarBoundaryTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function payloadBearingEventTypes(): iterable
    {
        foreach ([
            'executionStarted',
            'executionTerminated',
            'taskScheduled',
            'taskCompleted',
            'taskFailed',
            'childWorkflowInstanceCreated',
            'childWorkflowInstanceCompleted',
            'childWorkflowInstanceFailed',
            'timerFired',
            'eventRaised',
        ] as $type) {
            yield $type => [$type];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('payloadBearingEventTypes')]
    public function testHistoryEventWhoseTypeNamesAMissingPayloadIsRejected(string $type): void
    {
        $this->expectException(InvalidSidecarMessageException::class);
        $this->expectExceptionMessage("History event '{$type}' has no payload.");

        HistoryEventMapper::map(TypeOnlyHistoryEvent::of($type));
    }

    public function testHistoryEventOfAnUnknownTypeKeepsOnlyItsType(): void
    {
        $converted = HistoryEventMapper::map(TypeOnlyHistoryEvent::of('somethingFromANewerSidecar'));

        $this->assertEquals(new Unrecognized('somethingFromANewerSidecar'), $converted->data);
    }

    public function testFailureEventWithoutDetailsKeepsTheGenericActivityFailure(): void
    {
        $event = new Proto\HistoryEvent()->setTaskFailed(new Proto\TaskFailedEvent()->setTaskScheduledId(2));

        $converted = HistoryEventMapper::map($event);

        $this->assertEquals(new Failed(2, new FailureDetails('ActivityFailed', 'Activity failed')), $converted->data);
    }

    public function testCompletionAndEventHistoryMapToTypedEvents(): void
    {
        $payload = new Google\Protobuf\StringValue()->setValue('{"n":1}');

        $taskCompleted = HistoryEventMapper::map(new Proto\HistoryEvent()->setTaskCompleted(
            new Proto\TaskCompletedEvent()
                ->setTaskScheduledId(4)
                ->setResult($payload),
        ));
        $childCompleted = HistoryEventMapper::map(new Proto\HistoryEvent()->setChildWorkflowInstanceCompleted(
            new Proto\ChildWorkflowInstanceCompletedEvent()
                ->setTaskScheduledId(5)
                ->setResult($payload),
        ));
        $raised = HistoryEventMapper::map(new Proto\HistoryEvent()->setEventRaised(
            new Proto\EventRaisedEvent()
                ->setName('approved')
                ->setInput($payload),
        ));
        $terminated = HistoryEventMapper::map(new Proto\HistoryEvent()->setExecutionTerminated(new Proto\ExecutionTerminatedEvent()->setInput(
            $payload,
        )));
        $timerFired = HistoryEventMapper::map(new Proto\HistoryEvent()->setTimerFired(new Proto\TimerFiredEvent()->setTimerId(
            9,
        )));

        $this->assertEquals(new Completed(4, ['n' => 1]), $taskCompleted->data);
        $this->assertEquals(new Completed(5, ['n' => 1]), $childCompleted->data);
        $this->assertEquals(new EventRaised('approved', ['n' => 1]), $raised->data);
        $this->assertEquals(new ExecutionTerminated(['n' => 1]), $terminated->data);
        $this->assertEquals(new Completed(9), $timerFired->data);
    }

    public function testTurnAndSuspensionEventsNeedNoPayload(): void
    {
        foreach ([
            'workflowStarted' => new WorkflowStarted(),
            'executionSuspended' => new ExecutionSuspended(),
            'executionResumed' => new ExecutionResumed(),
        ] as $type => $expected) {
            $this->assertEquals($expected, HistoryEventMapper::map(TypeOnlyHistoryEvent::of($type))->data, $type);
        }
    }

    public function testTimerCreatedNeedsNoPayload(): void
    {
        $converted = HistoryEventMapper::map(TypeOnlyHistoryEvent::of('timerCreated'));

        $this->assertEquals(new TimerCreated(6), $converted->data);
    }

    public function testOrchestratorWithAnUnreadableHistoryFailsTheWorkItemInsteadOfThrowing(): void
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Checkout', static fn() => null);
        $worker = new TestableTaskHubGrpcWorker();
        $request = new Proto\WorkflowRequest()
            ->setInstanceId('checkout-1')
            ->setPastEvents([TypeOnlyHistoryEvent::of('executionStarted')]);

        $worker->processWorkItemForTest(
            new Proto\WorkItem()
                ->setWorkflowRequest($request)
                ->setCompletionToken('token'),
            $registry,
        );

        $responses = $worker->getWorkflowResponses();
        $this->assertCount(1, $responses);
        $this->assertSame('token', $responses[0]->getCompletionToken());
        $failure = $responses[0]->getActions()[0]->getCompleteWorkflow()->getFailureDetails();
        $this->assertSame(InvalidSidecarMessageException::class, $failure->getErrorType());
        $this->assertSame("History event 'executionStarted' has no payload.", $failure->getErrorMessage());
    }

    public function testWorkItemWithoutARequestIsIgnored(): void
    {
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest(new Proto\WorkItem()->setCompletionToken('token'), new Registry());

        $this->assertSame([], $worker->getWorkflowResponses());
        $this->assertSame([], $worker->getActivityResponses());
    }

    public function testActivityRequestWithoutAWorkflowInstanceRunsWithAnEmptyInstanceId(): void
    {
        $registry = new Registry();
        $registry->addNamedActivity('Echo', static fn(Dapr\Workflow\Runtime\ActivityContext $ctx, mixed $input) => [
            $ctx->getInstanceId(),
            $ctx->getTaskExecutionId(),
            $input,
        ]);
        $worker = new TestableTaskHubGrpcWorker();
        $request = new Proto\ActivityRequest()
            ->setName('Echo')
            ->setTaskId(3)
            ->setTaskExecutionId('tx-1')
            ->setInput(new Google\Protobuf\StringValue()->setValue('{"a":1}'));

        $worker->processWorkItemForTest(
            new Proto\WorkItem()
                ->setActivityRequest($request)
                ->setCompletionToken('token'),
            $registry,
        );

        $response = $worker->getActivityResponses()[0];
        $this->assertSame(3, $response->getTaskId());
        $this->assertSame('["","tx-1",{"a":1}]', $response->getResult()->getValue());
    }

    public function testActivityRequestWithAWorkflowInstanceCarriesItsInstanceId(): void
    {
        $registry = new Registry();
        $registry->addNamedActivity('Echo', static fn(Dapr\Workflow\Runtime\ActivityContext $ctx) => $ctx->getInstanceId());
        $worker = new TestableTaskHubGrpcWorker();
        $request = new Proto\ActivityRequest()
            ->setName('Echo')
            ->setWorkflowInstance(new Proto\WorkflowInstance()->setInstanceId('wf-7'));

        $worker->processWorkItemForTest(
            new Proto\WorkItem()
                ->setActivityRequest($request)
                ->setCompletionToken('token'),
            $registry,
        );

        $response = $worker->getActivityResponses()[0];
        $this->assertSame('wf-7', $response->getInstanceId());
        $this->assertSame('"wf-7"', $response->getResult()->getValue());
    }

    public function testCustomStatusAndContinueAsNewInputReachTheSidecar(): void
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Loop', static function (Dapr\Workflow\Runtime\WorkflowContext $ctx) {
            $ctx->setCustomStatus(['step' => 'one']);
            $ctx->continueAsNew(['round' => 2]);
        });
        $registry->addNamedOrchestrator('Status', static function (Dapr\Workflow\Runtime\WorkflowContext $ctx) {
            $ctx->setCustomStatus(['step' => 'one']);

            return 'done';
        });
        $worker = new TestableTaskHubGrpcWorker();

        foreach (['Loop', 'Status'] as $name) {
            $request = new Proto\WorkflowRequest()
                ->setInstanceId($name . '-1')
                ->setNewEvents([
                    new Proto\HistoryEvent()->setExecutionStarted(new Proto\ExecutionStartedEvent()->setName($name)),
                ]);
            $worker->processWorkItemForTest(
                new Proto\WorkItem()
                    ->setWorkflowRequest($request)
                    ->setCompletionToken('token'),
                $registry,
            );
        }

        [$loop, $status] = $worker->getWorkflowResponses();
        $continued = $loop->getActions()[0]->getCompleteWorkflow();
        $this->assertSame(
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW,
            $continued->getWorkflowStatus(),
        );
        $this->assertSame('{"round":2}', $continued->getResult()->getValue());
        $this->assertSame('{"step":"one"}', $status->getCustomStatus()->getValue());
    }

    /** @return iterable<string, array{OrchestrationAction, int}> */
    public static function completions(): iterable
    {
        yield 'completed' => [
            new CompleteOrchestration(null),
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED,
        ];
        yield 'failed' => [
            new FailOrchestration(new FailureDetails('E', 'm')),
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED,
        ];
        yield 'terminated' => [
            new TerminateOrchestration(null),
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_TERMINATED,
        ];
        yield 'continued as new' => [
            new ContinueAsNew(null),
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW,
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('completions')]
    public function testEachCompletionActionMapsToItsWorkflowStatus(OrchestrationAction $action, int $expected): void
    {
        $this->assertSame($expected, WorkflowActionMapper::map(0, $action)->getCompleteWorkflow()->getWorkflowStatus());
    }

    public function testCompletionPayloadsReachTheResultOfEachNonFailedStatus(): void
    {
        $results = array_map(
            static fn(OrchestrationAction $action): string => WorkflowActionMapper::map(4, $action)
                ->getCompleteWorkflow()
                ->getResult()
                ->getValue(),
            [new CompleteOrchestration(['ok' => true]), new TerminateOrchestration('stopped'), new ContinueAsNew(2)],
        );

        $this->assertSame(['{"ok":true}', '"stopped"', '2'], $results);
        $this->assertSame(4, WorkflowActionMapper::map(4, new CompleteOrchestration(null))->getId());
    }

    public function testFailedCompletionCarriesTheFailureAndItsCause(): void
    {
        $failure = new FailureDetails(
            'Outer',
            'outer failed',
            'trace',
            true,
            new FailureDetails('Inner', 'inner failed'),
        );

        $details = WorkflowActionMapper::map(
            0,
            new FailOrchestration($failure),
        )->getCompleteWorkflow()->getFailureDetails();

        $this->assertSame(['Outer', 'outer failed', 'trace', true], [
            $details->getErrorType(),
            $details->getErrorMessage(),
            $details->getStackTraceUnwrapped(),
            $details->getIsNonRetriable(),
        ]);
        $this->assertSame(['Inner', 'inner failed', false], [
            $details->getInnerFailure()->getErrorType(),
            $details->getInnerFailure()->getErrorMessage(),
            $details->getInnerFailure()->getIsNonRetriable(),
        ]);
        $this->assertFalse($details->getInnerFailure()->hasStackTrace());
        $this->assertFalse($details->getInnerFailure()->hasInnerFailure());
    }

    public function testChildWorkflowActionKeepsAnAbsentVersionAndRetryParentApart(): void
    {
        $first = WorkflowActionMapper::map(2, new CreateChildWorkflow('c', 'Child', null))->getCreateChildWorkflow();
        $retry = WorkflowActionMapper::map(
            3,
            new CreateChildWorkflow('c2', 'Child', null, 'v2', 'c'),
        )->getCreateChildWorkflow();

        $this->assertNull($first->getVersion());
        $this->assertNull($first->getRetryParentInstanceInfo());
        $this->assertSame('v2', $retry->getVersionUnwrapped());
        $this->assertSame('c', $retry->getRetryParentInstanceInfo()->getInstanceID());
    }

    public function testScheduleTaskActionCarriesNameInputAndTaskExecutionId(): void
    {
        $action = WorkflowActionMapper::map(5, new ScheduleTask('Charge', ['n' => 1], 'tx-1'));

        $this->assertSame(5, $action->getId());
        $this->assertSame(['Charge', '{"n":1}', 'tx-1'], [
            $action->getScheduleTask()->getName(),
            $action->getScheduleTask()->getInput()->getValue(),
            $action->getScheduleTask()->getTaskExecutionId(),
        ]);
    }

    public function testEachTimerVariantCarriesItsOrigin(): void
    {
        $fireAt = new DateTimeImmutable('2025-06-15T14:30:00.123456+00:00');
        $plain = WorkflowActionMapper::map(1, new CreateTimer($fireAt))->getCreateTimer();
        $event = WorkflowActionMapper::map(2, new CreateEventTimeout($fireAt, 'approved'))->getCreateTimer();
        $activity = WorkflowActionMapper::map(
            3,
            new CreateActivityRetryTimer('Charge-retry', $fireAt, 'tx-1'),
        )->getCreateTimer();
        $child = WorkflowActionMapper::map(
            4,
            new CreateChildWorkflowRetryTimer('Child-retry', $fireAt, 'first-instance'),
        )->getCreateTimer();

        $this->assertTrue($plain->hasCreateTimer());
        $this->assertSame('approved', $event->getExternalEvent()->getName());
        $this->assertSame(['Charge-retry', 'tx-1'], [
            $activity->getName(),
            $activity->getActivityRetry()->getTaskExecutionId(),
        ]);
        $this->assertSame(['Child-retry', 'first-instance'], [
            $child->getName(),
            $child->getChildWorkflowRetry()->getInstanceId(),
        ]);
        $this->assertSame('', $plain->getName());
    }

    public function testTimerDeadlinesAreSentWithMillisecondPrecision(): void
    {
        $fireAt = new DateTimeImmutable('2025-06-15T14:30:00.123456+00:00');

        $timestamp = WorkflowActionMapper::map(1, new CreateTimer($fireAt))->getCreateTimer()->getFireAt();

        $this->assertSame($fireAt->getTimestamp(), $timestamp->getSeconds());
        $this->assertSame(123_000_000, $timestamp->getNanos());
    }

    public function testFailingOrchestratorAndActivityReportTheSameFailureDetails(): void
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Flow', static function (): never {
            throw new Dapr\Workflow\Runtime\NonRetriableException('no retry');
        });
        $registry->addNamedActivity('Step', static function (): never {
            throw new Dapr\Workflow\Runtime\NonRetriableException('no retry');
        });
        $worker = new TestableTaskHubGrpcWorker();
        $workflowRequest = new Proto\WorkflowRequest()
            ->setInstanceId('flow-1')
            ->setNewEvents([
                new Proto\HistoryEvent()->setExecutionStarted(new Proto\ExecutionStartedEvent()->setName('Flow')),
            ]);

        $worker->processWorkItemForTest(
            new Proto\WorkItem()
                ->setWorkflowRequest($workflowRequest)
                ->setCompletionToken('token'),
            $registry,
        );
        $worker->processWorkItemForTest(
            new Proto\WorkItem()
                ->setActivityRequest(new Proto\ActivityRequest()->setName('Step'))
                ->setCompletionToken('token'),
            $registry,
        );

        $workflowAction = $worker->getWorkflowResponses()[0]->getActions()[0];
        $this->assertSame(0, $workflowAction->getId());
        $fromWorkflow = $workflowAction->getCompleteWorkflow()->getFailureDetails();
        $fromActivity = $worker->getActivityResponses()[0]->getFailureDetails();
        foreach ([$fromWorkflow, $fromActivity] as $details) {
            $this->assertSame(Dapr\Workflow\Runtime\NonRetriableException::class, $details->getErrorType());
            $this->assertSame('no retry', $details->getErrorMessage());
            $this->assertTrue($details->getIsNonRetriable());
            $this->assertNotSame('', $details->getStackTraceUnwrapped());
        }
        $this->assertSame(
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED,
            $workflowAction->getCompleteWorkflow()->getWorkflowStatus(),
        );
    }

    public function testJsonPayloadDecodesAbsentEmptyInvalidAndValidText(): void
    {
        $this->assertNull(JsonPayload::decode(null));
        $this->assertNull(JsonPayload::decode(''));
        $this->assertSame('not json', JsonPayload::decode('not json'));
        $this->assertSame(['a' => [1, 2]], JsonPayload::decode('{"a":[1,2]}'));
        $this->assertNull(JsonPayload::decode('null'));
        $this->assertSame(0, JsonPayload::decode('0'));
    }

    public function testJsonPayloadLeavesOutNullAndWhatHasNoJsonForm(): void
    {
        $this->assertNull(JsonPayload::encode(null));
        $this->assertNull(JsonPayload::encode(NAN));
        $this->assertSame('false', JsonPayload::encode(false)->getValue());
        $this->assertSame('{"a":1}', JsonPayload::encode(['a' => 1])->getValue());
    }

    public function testStreamFeedsWorkItemsToTheWorkerAndChecksTheFinalStatus(): void
    {
        $registry = new Registry();
        $registry->addNamedActivity(
            'Echo',
            static fn(Dapr\Workflow\Runtime\ActivityContext $ctx, mixed $input) => $input,
        );
        $worker = new StreamingTestWorker();
        $request = new Proto\ActivityRequest()
            ->setName('Echo')
            ->setTaskId(1);
        $worker->useStream([new Proto\WorkItem()
            ->setActivityRequest($request)
            ->setCompletionToken('token')], code: 0);

        $worker->pull($registry);

        $this->assertCount(1, $worker->getActivityResponses());
    }

    public function testStopRequestedByAWorkItemCancelsTheStreamWithoutTakingTheNextItem(): void
    {
        $registry = new Registry();
        $worker = new StreamingTestWorker();
        $registry->addNamedActivity('Stop', static function () use ($worker): string {
            $worker->stop();

            return 'stopped';
        });
        $item = static fn(int $taskId): Proto\WorkItem => new Proto\WorkItem()
            ->setActivityRequest(
                new Proto\ActivityRequest()
                    ->setName('Stop')
                    ->setTaskId($taskId),
            )
            ->setCompletionToken('token');
        // 1 is gRPC's CANCELLED: a requested stop must not surface the cancelled stream as a failure.
        $stream = $worker->useStream([$item(1), $item(2)], code: 1);

        $worker->pull($registry);

        $this->assertCount(1, $worker->getActivityResponses());
        $this->assertTrue($stream->cancelled);
    }

    public function testStopBeforeDeliveryDoesNotStartAnotherActivity(): void
    {
        $worker = new StreamingTestWorker();
        $stream = $worker->useStream([
            new Proto\WorkItem()->setActivityRequest(new Proto\ActivityRequest()->setName('Echo')),
        ], code: 1);
        $worker->stop();

        $worker->pull(new Registry());

        $this->assertCount(0, $worker->getActivityResponses());
        $this->assertTrue($stream->cancelled);
    }

    public function testStreamMessageThatIsNotAWorkItemSurfaces(): void
    {
        $worker = new StreamingTestWorker();
        $worker->useStream([new Proto\WorkflowRequest()], code: 0);

        $this->expectException(InvalidSidecarMessageException::class);
        $this->expectExceptionMessage(
            'The GetWorkItems stream yielded Dapr\Workflow\Proto\WorkflowRequest instead of a WorkItem.',
        );

        $worker->pull(new Registry());
    }

    public function testStreamThatIsNotIterableSurfaces(): void
    {
        $worker = new StreamingTestWorker();
        $worker->useStream('not a stream', code: 0);

        $this->expectException(InvalidSidecarMessageException::class);
        $this->expectExceptionMessage('The GetWorkItems stream is not iterable.');

        $worker->pull(new Registry());
    }

    public function testStreamEndingWithAFailureStatusSurfaces(): void
    {
        $worker = new StreamingTestWorker();
        $worker->useStream([], code: 14, details: 'sidecar gone');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GetWorkItems failed: [14] sidecar gone');

        $worker->pull(new Registry());
    }

    public function testSidecarCallBeforeTheClientExistsExplainsWhy(): void
    {
        $worker = new StreamingTestWorker();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The sidecar client is not initialized. Call start() first.');

        $worker->pull(new Registry());
    }
}

/**
 * A history event that reports a type without carrying its payload. The generated class cannot build
 * one: setting a oneof to null clears it. The subclass skips the generated constructor, which only
 * accepts generated classes, so every payload getter is overridden.
 */
class TypeOnlyHistoryEvent extends Proto\HistoryEvent
{
    private string $type = '';

    public static function of(string $type): self
    {
        $event = new ReflectionClass(self::class)->newInstanceWithoutConstructor();
        $event->type = $type;

        return $event;
    }

    #[\Override]
    public function getEventType()
    {
        return $this->type;
    }

    #[\Override]
    public function getEventId()
    {
        return 6;
    }

    #[\Override]
    public function getExecutionStarted()
    {
        return null;
    }

    #[\Override]
    public function getExecutionTerminated()
    {
        return null;
    }

    #[\Override]
    public function getTaskScheduled()
    {
        return null;
    }

    #[\Override]
    public function getTaskCompleted()
    {
        return null;
    }

    #[\Override]
    public function getTaskFailed()
    {
        return null;
    }

    #[\Override]
    public function getChildWorkflowInstanceCreated()
    {
        return null;
    }

    #[\Override]
    public function getChildWorkflowInstanceCompleted()
    {
        return null;
    }

    #[\Override]
    public function getChildWorkflowInstanceFailed()
    {
        return null;
    }

    #[\Override]
    public function getTimerFired()
    {
        return null;
    }

    #[\Override]
    public function getEventRaised()
    {
        return null;
    }
}

/**
 * Runs `getWorkItems()` against a canned stream, without ext-grpc.
 */
class StreamingTestWorker extends TaskHubGrpcWorker
{
    /** @var list<Proto\ActivityResponse> */
    private array $activityResponses = [];

    /**
     * @param mixed $messages What the stream's `responses()` returns
     */
    public function useStream(mixed $messages, int $code, string $details = ''): CannedStream
    {
        if (!defined('Grpc\STATUS_OK')) {
            define('Grpc\STATUS_OK', 0);
        }

        $stream = new CannedStream($messages, $code, $details);
        $this->client = new CannedSidecarClientFactory()->create($stream);

        return $stream;
    }

    public function pull(Dapr\Workflow\Runtime\Registry $registry): void
    {
        $this->getWorkItems($registry);
    }

    /** @return list<Proto\ActivityResponse> */
    public function getActivityResponses(): array
    {
        return $this->activityResponses;
    }

    #[\Override]
    protected function sendActivityResponse(Proto\ActivityResponse $response): void
    {
        $this->activityResponses[] = $response;
    }
}

class CannedSidecarClientFactory
{
    public function create(CannedStream $stream): Proto\TaskHubSidecarServiceClient
    {
        $client = new ReflectionClass(CannedSidecarClient::class)->newInstanceWithoutConstructor();
        $client->stream = $stream;

        return $client;
    }
}

class CannedSidecarClient extends Proto\TaskHubSidecarServiceClient
{
    public CannedStream $stream;

    #[\Override]
    public function GetWorkItems(Proto\GetWorkItemsRequest $argument, $metadata = [], $options = [])
    {
        return $this->stream;
    }
}

class CannedStream extends Grpc\ServerStreamingCall
{
    public bool $cancelled = false;

    public function __construct(
        private readonly mixed $messages,
        private readonly int $code,
        private readonly string $details,
    ) {}

    #[\Override]
    public function responses()
    {
        return $this->messages;
    }

    #[\Override]
    public function cancel(): void
    {
        $this->cancelled = true;
    }

    #[\Override]
    public function getStatus()
    {
        return (object) ['code' => $this->code, 'details' => $this->details];
    }
}
