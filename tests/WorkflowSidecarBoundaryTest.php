<?php

declare(strict_types=1);

use Dapr\Mocks\TestableTaskHubGrpcWorker;
use Dapr\Workflow\Proto;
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

        (new TestableTaskHubGrpcWorker())->convertHistoryEventForTest(TypeOnlyHistoryEvent::of($type));
    }

    public function testHistoryEventOfAnUnknownTypeKeepsOnlyTheCommonFields(): void
    {
        $converted = (new TestableTaskHubGrpcWorker())->convertHistoryEventForTest(
            TypeOnlyHistoryEvent::of('somethingFromANewerSidecar'),
        );

        $this->assertSame(['type', 'eventId', 'timestamp'], array_keys($converted));
        $this->assertSame('somethingFromANewerSidecar', $converted['type']);
    }

    public function testFailureEventWithoutDetailsKeepsTheGenericActivityFailure(): void
    {
        $event = new Proto\HistoryEvent()->setTaskFailed(new Proto\TaskFailedEvent()->setTaskScheduledId(2));

        $converted = (new TestableTaskHubGrpcWorker())->convertHistoryEventForTest($event);

        $this->assertSame(
            [
                'errorType' => 'ActivityFailed',
                'errorMessage' => 'Activity failed',
                'stackTrace' => null,
                'isNonRetriable' => false,
                'innerFailure' => null,
            ],
            $converted['failureDetails'],
        );
    }

    public function testCompletionAndEventHistoryMapToTheExecutorFormat(): void
    {
        $worker = new TestableTaskHubGrpcWorker();
        $payload = new Google\Protobuf\StringValue()->setValue('{"n":1}');

        $taskCompleted = $worker->convertHistoryEventForTest(
            new Proto\HistoryEvent()->setTaskCompleted(
                new Proto\TaskCompletedEvent()->setTaskScheduledId(4)->setResult($payload),
            ),
        );
        $childCompleted = $worker->convertHistoryEventForTest(
            new Proto\HistoryEvent()->setChildWorkflowInstanceCompleted(
                new Proto\ChildWorkflowInstanceCompletedEvent()->setTaskScheduledId(5)->setResult($payload),
            ),
        );
        $raised = $worker->convertHistoryEventForTest(
            new Proto\HistoryEvent()->setEventRaised(new Proto\EventRaisedEvent()->setName('approved')->setInput($payload)),
        );
        $terminated = $worker->convertHistoryEventForTest(
            new Proto\HistoryEvent()->setExecutionTerminated(new Proto\ExecutionTerminatedEvent()->setInput($payload)),
        );
        $timerFired = $worker->convertHistoryEventForTest(
            new Proto\HistoryEvent()->setTimerFired(new Proto\TimerFiredEvent()->setTimerId(9)),
        );

        $this->assertSame([4, ['n' => 1]], [$taskCompleted['taskId'], $taskCompleted['result']]);
        $this->assertSame([5, ['n' => 1]], [$childCompleted['taskId'], $childCompleted['result']]);
        $this->assertSame(['approved', ['n' => 1]], [$raised['eventName'], $raised['data']]);
        $this->assertSame(['n' => 1], $terminated['output']);
        $this->assertSame(9, $timerFired['taskId']);
    }

    public function testTimerCreatedNeedsNoPayload(): void
    {
        $converted = (new TestableTaskHubGrpcWorker())->convertHistoryEventForTest(
            TypeOnlyHistoryEvent::of('timerCreated'),
        );

        $this->assertSame(6, $converted['taskId']);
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
            new Proto\WorkItem()->setWorkflowRequest($request)->setCompletionToken('token'),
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
            new Proto\WorkItem()->setActivityRequest($request)->setCompletionToken('token'),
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
            new Proto\WorkItem()->setActivityRequest($request)->setCompletionToken('token'),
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
                new Proto\WorkItem()->setWorkflowRequest($request)->setCompletionToken('token'),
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

    public function testActionMapperRejectsAnUnknownActionType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown action type 'teleport'");

        WorkflowActionMapper::map(1, ['type' => 'teleport']);
    }

    public function testActionMapperRejectsAnActionWithoutAType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Action field 'type' must be a string");

        WorkflowActionMapper::map(1, ['taskId' => 1]);
    }

    public function testActionMapperRejectsAMissingRequiredField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Action field 'name' must be a string, but it is missing or null.");

        WorkflowActionMapper::map(1, ['type' => 'scheduleTask', 'input' => null, 'taskExecutionId' => 'tx']);
    }

    public function testActionMapperRejectsAFieldOfTheWrongType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Action field 'taskExecutionId' must be a string, but it is int.");

        WorkflowActionMapper::map(1, ['type' => 'scheduleTask', 'name' => 'A', 'input' => null, 'taskExecutionId' => 7]);
    }

    public function testActionMapperRejectsAnUnknownRetryTimerOrigin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown retry timer origin 'sideways'");

        WorkflowActionMapper::map(1, [
            'type' => 'createRetryTimer',
            'name' => 'A-retry',
            'fireAt' => '2025-06-15T14:30:00+00:00',
            'origin' => 'sideways',
        ]);
    }

    /** @return iterable<string, array{string, int}> */
    public static function workflowStatuses(): iterable
    {
        yield 'completed' => ['completed', Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED];
        yield 'failed' => ['failed', Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED];
        yield 'terminated' => ['terminated', Proto\OrchestrationStatus::ORCHESTRATION_STATUS_TERMINATED];
        yield 'continued_as_new' => ['continued_as_new', Proto\OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('workflowStatuses')]
    public function testCompletionActionMapsEachWorkflowStatus(string $status, int $expected): void
    {
        $action = WorkflowActionMapper::map(0, ['type' => 'completeOrchestration', 'status' => $status, 'result' => null]);

        $this->assertSame($expected, $action->getCompleteWorkflow()->getWorkflowStatus());
    }

    public function testActionMapperRejectsAnUnknownWorkflowStatus(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown workflow status 'paused'");

        WorkflowActionMapper::map(1, ['type' => 'completeOrchestration', 'status' => 'paused', 'result' => null]);
    }

    public function testCompletionWithoutAStatusIsCompleted(): void
    {
        $action = WorkflowActionMapper::map(4, ['type' => 'completeOrchestration', 'result' => ['ok' => true]]);

        $this->assertSame(4, $action->getId());
        $this->assertSame(
            Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED,
            $action->getCompleteWorkflow()->getWorkflowStatus(),
        );
        $this->assertSame('{"ok":true}', $action->getCompleteWorkflow()->getResult()->getValue());
    }

    public function testChildWorkflowActionKeepsAnAbsentVersionAndRetryParentApart(): void
    {
        $first = WorkflowActionMapper::map(2, [
            'type' => 'createChildWorkflow',
            'instanceId' => 'c',
            'name' => 'Child',
            'input' => null,
            'version' => null,
        ])->getCreateChildWorkflow();
        $retry = WorkflowActionMapper::map(3, [
            'type' => 'createChildWorkflow',
            'instanceId' => 'c2',
            'name' => 'Child',
            'input' => null,
            'version' => 'v2',
            'retryParentInstanceId' => 'c',
        ])->getCreateChildWorkflow();

        $this->assertNull($first->getVersion());
        $this->assertNull($first->getRetryParentInstanceInfo());
        $this->assertSame('v2', $retry->getVersionUnwrapped());
        $this->assertSame('c', $retry->getRetryParentInstanceInfo()->getInstanceID());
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
        $registry->addNamedActivity('Echo', static fn(Dapr\Workflow\Runtime\ActivityContext $ctx, mixed $input) => $input);
        $worker = new StreamingTestWorker();
        $request = new Proto\ActivityRequest()->setName('Echo')->setTaskId(1);
        $worker->useStream(
            [new Proto\WorkItem()->setActivityRequest($request)->setCompletionToken('token')],
            code: 0,
        );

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
            ->setActivityRequest(new Proto\ActivityRequest()->setName('Stop')->setTaskId($taskId))
            ->setCompletionToken('token');
        // 1 is gRPC's CANCELLED: a requested stop must not surface the cancelled stream as a failure.
        $stream = $worker->useStream([$item(1), $item(2)], code: 1);

        $worker->pull($registry);

        $this->assertCount(1, $worker->getActivityResponses());
        $this->assertTrue($stream->cancelled);
    }

    public function testStreamMessageThatIsNotAWorkItemSurfaces(): void
    {
        $worker = new StreamingTestWorker();
        $worker->useStream([new Proto\WorkflowRequest()], code: 0);

        $this->expectException(InvalidSidecarMessageException::class);
        $this->expectExceptionMessage('The GetWorkItems stream yielded Dapr\Workflow\Proto\WorkflowRequest instead of a WorkItem.');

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
