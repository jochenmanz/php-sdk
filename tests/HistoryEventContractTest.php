<?php

declare(strict_types=1);

use Dapr\Workflow\Runtime\Action\CompleteOrchestration;
use Dapr\Workflow\Runtime\Action\CreateTimer;
use Dapr\Workflow\Runtime\FailureDetails;
use Dapr\Workflow\Runtime\History;
use Dapr\Workflow\Runtime\HistoryEventArrays;
use Dapr\Workflow\Runtime\OrchestrationExecutor;
use Dapr\Workflow\Runtime\TaskFailedException;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\TestCase;

/**
 * The history the executor replays is a typed contract. `HistoryEventArrays` keeps the array format of hand-built
 * history working and rejects what an event cannot work without at the boundary, not deep in the replay.
 */
// @mago-expect lint:too-many-methods — one test per rule of the contract
class HistoryEventContractTest extends TestCase
{
    public function testArrayHistoryAndTypedHistoryReplayIdentically(): void
    {
        $orchestrator = static function (WorkflowContext $ctx): Generator {
            $paid = yield $ctx->callActivity('Charge', ['amount' => 5]);
            try {
                yield $ctx->callActivity('Ship');
            } catch (TaskFailedException $e) {
                $reason = $e->errorMessage;
            }
            $approved = yield $ctx->waitForExternalEvent('approved');

            return [$paid, $reason, $approved];
        };
        $at = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $arrays = [
            ['type' => 'workflowStarted', 'timestamp' => $at],
            ['type' => 'executionStarted', 'name' => 'Wf', 'input' => null, 'scheduledTime' => $at],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge'],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'receipt'],
            ['type' => 'taskScheduled', 'taskId' => 2, 'name' => 'Ship'],
            ['type' => 'taskFailed', 'taskId' => 2, 'failureDetails' => ['errorType' => 'E', 'errorMessage' => 'lost']],
            ['type' => 'eventRaised', 'eventName' => 'approved', 'data' => 'yes'],
        ];
        $typed = [
            new History\HistoryEvent(new History\WorkflowStarted(), $at),
            new History\HistoryEvent(new History\ExecutionStarted('Wf', null, $at)),
            new History\HistoryEvent(new History\TaskScheduled(1, 'Charge')),
            new History\HistoryEvent(new History\Completed(1, 'receipt')),
            new History\HistoryEvent(new History\TaskScheduled(2, 'Ship')),
            new History\HistoryEvent(new History\Failed(2, new FailureDetails('E', 'lost'))),
            new History\HistoryEvent(new History\EventRaised('approved', 'yes')),
        ];

        $fromArrays = new OrchestrationExecutor('wf-1')->execute(
            $orchestrator,
            null,
            array_slice($arrays, 0, 6),
            array_slice($arrays, 6),
        );
        $fromEvents = new OrchestrationExecutor('wf-1')->execute(
            $orchestrator,
            null,
            array_slice($typed, 0, 6),
            array_slice($typed, 6),
        );

        $this->assertEquals($fromArrays, $fromEvents);
        $this->assertEquals([3 => new CompleteOrchestration(['receipt', 'lost', 'yes'])], $fromEvents->actions);
    }

    public function testTypedAndArrayEventsMixInOneHistory(): void
    {
        $result = new OrchestrationExecutor('wf-1')->execute(
            static function (WorkflowContext $ctx): Generator {
                return yield $ctx->callActivity('Charge');
            },
            null,
            [new History\HistoryEvent(new History\TaskScheduled(1, 'Charge'))],
            [['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'ok']],
        );

        $this->assertEquals([2 => new CompleteOrchestration('ok')], $result->actions);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function eventsMissingARequiredField(): iterable
    {
        foreach ([
            'taskScheduled',
            'childWorkflowInstanceCreated',
            'timerCreated',
            'taskCompleted',
            'childWorkflowInstanceCompleted',
            'timerFired',
            'taskFailed',
            'childWorkflowInstanceFailed',
        ] as $type) {
            yield "{$type} without taskId" => [$type, ['type' => $type]];
            yield "{$type} with a non-integer taskId" => [$type, ['type' => $type, 'taskId' => 'one']];
        }
    }

    /** @param array<string, mixed> $event */
    #[\PHPUnit\Framework\Attributes\DataProvider('eventsMissingARequiredField')]
    public function testEventWithoutAnIntegerTaskIdIsRejectedAtTheBoundary(string $type, array $event): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("History event '{$type}' needs an integer 'taskId'.");

        HistoryEventArrays::read($event);
    }

    public function testExecuteRejectsAMalformedEventBeforeRunningTheOrchestrator(): void
    {
        $ran = false;

        try {
            new OrchestrationExecutor('wf-1')->execute(
                static function () use (&$ran): void {
                    $ran = true;
                },
                null,
                [['type' => 'taskCompleted', 'result' => 'x']],
            );
            $this->fail('A completion without a task ID must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertFalse($ran);
        }
    }

    public function testRaisedEventWithoutAStringNameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("History event 'eventRaised' needs a string 'eventName'.");

        HistoryEventArrays::read(['type' => 'eventRaised', 'data' => 1]);
    }

    public function testOptionalFieldsDefaultAsTheArrayFormatAlwaysDid(): void
    {
        $this->assertEquals(
            new History\HistoryEvent(new History\ExecutionStarted('', null, null)),
            HistoryEventArrays::read(['type' => 'executionStarted']),
        );
        $this->assertEquals(
            new History\HistoryEvent(new History\Completed(3, null)),
            HistoryEventArrays::read(['type' => 'taskCompleted', 'taskId' => 3]),
        );
        $this->assertEquals(
            new History\HistoryEvent(new History\Failed(3, new FailureDetails('ActivityFailed', 'Activity failed'))),
            HistoryEventArrays::read(['type' => 'taskFailed', 'taskId' => 3]),
        );
        $this->assertEquals(
            new History\HistoryEvent(new History\TaskScheduled(3, '', '')),
            HistoryEventArrays::read(['type' => 'taskScheduled', 'taskId' => 3]),
        );
        $this->assertEquals(
            new History\HistoryEvent(new History\ExecutionTerminated(null)),
            HistoryEventArrays::read(['type' => 'executionTerminated']),
        );
    }

    public function testEventOfAnyOtherTypeIsUnrecognizedAndKeepsItsTimestamp(): void
    {
        $at = new DateTimeImmutable('2026-01-01T00:00:00+00:00');

        $this->assertEquals(
            new History\HistoryEvent(new History\Unrecognized('somethingNew'), $at),
            HistoryEventArrays::read(['type' => 'somethingNew', 'timestamp' => $at, 'taskId' => 'ignored']),
        );
        $this->assertEquals(
            new History\HistoryEvent(new History\Unrecognized('')),
            HistoryEventArrays::read(['timestamp' => 'not a date object']),
        );
    }

    public function testScheduledStartTimeAcceptsADateObjectOrAParsableString(): void
    {
        $at = new DateTimeImmutable('2026-03-04T05:06:07+00:00');

        $fromObject = HistoryEventArrays::read(['type' => 'executionStarted', 'scheduledTime' => $at]);
        $fromString = HistoryEventArrays::read([
            'type' => 'executionStarted',
            'scheduledTime' => '2026-03-04T05:06:07+00:00',
        ]);
        $fromGarbage = HistoryEventArrays::read(['type' => 'executionStarted', 'scheduledTime' => 'not a date']);

        $this->assertEquals(new History\ExecutionStarted('', null, $at), $fromObject->data);
        $this->assertEquals(new History\ExecutionStarted('', null, $at), $fromString->data);
        $this->assertEquals(new History\ExecutionStarted('', null, null), $fromGarbage->data);
    }

    public function testUnparsableScheduledStartFallsBackToTheFirstTurnTimestamp(): void
    {
        $turn = new DateTimeImmutable('2026-05-06T07:08:09+00:00');

        $result = new OrchestrationExecutor('wf-1')->execute(
            static function (WorkflowContext $ctx): Generator {
                yield $ctx->createTimer(60);
            },
            null,
            [],
            [
                ['type' => 'workflowStarted', 'timestamp' => $turn],
                ['type' => 'executionStarted', 'name' => 'Wf', 'scheduledTime' => 'not a date'],
            ],
        );

        $this->assertEquals([1 => new CreateTimer($turn->modify('+60 seconds'))], $result->actions);
    }

    public function testUnrecognizedEventsTakeTheirPlaceInHistoryButChangeNothing(): void
    {
        $orchestrator = static function (WorkflowContext $ctx): Generator {
            return yield $ctx->callActivity('Charge');
        };
        $withNoise = new OrchestrationExecutor('wf-1')->execute($orchestrator, null, [
            ['type' => 'somethingNew'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge'],
            ['type' => 'orchestratorNoise', 'eventId' => 99],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'ok'],
        ]);

        $this->assertEquals([2 => new CompleteOrchestration('ok')], $withNoise->actions);
    }

    public function testUnrecognizedEventsWaitBehindASuspensionAndTerminationStillCutsThroughIt(): void
    {
        $orchestrator = static function (WorkflowContext $ctx): Generator {
            return yield $ctx->callActivity('Charge');
        };
        $suspended = [
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge'],
            ['type' => 'executionSuspended'],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'ok'],
            ['type' => 'somethingNew'],
        ];

        $stillSuspended = new OrchestrationExecutor('wf-1')->execute($orchestrator, null, $suspended);
        $resumed = new OrchestrationExecutor('wf-1')->execute($orchestrator, null, $suspended, [
            ['type' => 'executionResumed'],
        ]);
        $terminated = new OrchestrationExecutor('wf-1')->execute($orchestrator, null, $suspended, [
            ['type' => 'executionTerminated', 'output' => 'stop'],
        ]);

        $this->assertSame([], $stillSuspended->actions);
        $this->assertEquals([2 => new CompleteOrchestration('ok')], $resumed->actions);
        $this->assertSame('stop', $terminated->actions[0]->output);
    }

    public function testEventWaitWithATimeoutReplaysFromTypedEvents(): void
    {
        $at = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $orchestrator = static function (WorkflowContext $ctx): Generator {
            $event = yield $ctx->waitForExternalEvent('go', timeoutSeconds: 30);

            return $event;
        };
        $events = [
            new History\HistoryEvent(new History\WorkflowStarted(), $at),
            new History\HistoryEvent(new History\TimerCreated(1)),
            new History\HistoryEvent(new History\EventRaised('go', 'now')),
        ];

        $result = new OrchestrationExecutor('wf-1')->execute($orchestrator, null, $events);

        $this->assertEquals([2 => new CompleteOrchestration('now')], $result->actions);
    }
}
