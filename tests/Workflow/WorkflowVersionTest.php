<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkflowActionMapper;
use Dapr\Workflow\Internal\Worker\WorkItemAddress;
use Dapr\Workflow\Registry;
use Dapr\Workflow\RegistryException;
use Dapr\Workflow\WorkflowContext;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Changing a workflow while instances are running. The test plays the sidecar: it stores the answers in a history as Dapr
 * 1.19 does, including the version of every turn.
 */
class WorkflowVersionTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    public function testARunningInstanceKeepsTheOldPathAndANewOneTakesThePatch(): void
    {
        $old = new Registry()->workflow('W', static function (WorkflowContext $context): Generator {
            yield $context->callActivity('A');
            yield $context->callActivity('C');
        });
        $new = self::patched();

        self::assertSame(['A'], $this->turn($old));
        self::assertSame(['B'], $this->turn($new, [self::completed(1)]), 'It reaches the patch for the first time');
        self::assertSame(['C'], $this->turn($new, [self::completed(2)]));
        self::assertSame(['completed'], $this->turn($new, [self::completed(3)]));

        $this->history = [];
        $this->turn($old);
        self::assertSame(['C'], $this->turn($old, [self::completed(1)]), 'It passes the point without the patch');
        $answer = $this->answer($new, [self::completed(2)]);
        self::assertCount(1, $answer['actions']);
        self::assertSame(
            WorkflowActionMapper::COMPLETED,
            $answer['actions'][0]['completeWorkflow']['workflowStatus'],
            'It stays on the old path',
        );
    }

    public function testEveryTurnRepeatsThePatchesInOrder(): void
    {
        $registry = new Registry()->workflow('W', static function (WorkflowContext $context): Generator {
            $answers = [$context->isPatched('7'), $context->isPatched('7')];
            yield $context->callActivity('A');
            $answers[] = $context->isPatched('second');
            yield $context->callActivity('B');

            return $answers;
        });
        $this->turn($registry);
        $this->turn($registry, [self::completed(1)]);
        self::assertSame(['7', 'second'], $this->recordedPatches());

        $answer = $this->answer($registry, [self::completed(2)]);
        self::assertSame(['7', 'second'], $answer['version']['patches']);
        self::assertSame('[true,true,true]', $answer['actions'][0]['completeWorkflow']['result']['value']);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    #[DataProvider('endings')]
    public function testAWorkflowThatEndsOtherwiseStillReportsItsPatches(array $events, int $status): void
    {
        $registry = new Registry()->workflow('W', static function (WorkflowContext $context): Generator {
            $context->isPatched('one');
            yield $context->callActivity('A');
        });
        $this->turn($registry);
        $answer = $this->answer($registry, $events);

        self::assertSame($status, $answer['actions'][0]['completeWorkflow']['workflowStatus']);
        self::assertSame(['one'], $answer['version']['patches'], 'Without them, Dapr stalls the instance');
    }

    /** @return iterable<string, array{list<array<string, mixed>>, int}> */
    public static function endings(): iterable
    {
        yield 'failed' => [
            [['eventId' => -1, 'taskFailed' => ['taskScheduledId' => 1, 'failureDetails' => ['errorType' => 'X', 'errorMessage' => 'x']]]],
            3,
        ];
        yield 'terminated' => [[['eventId' => -1, 'executionTerminated' => []]], 5];
    }

    public function testAPatchIsTakenAfterASuspensionInWhichTheResultArrived(): void
    {
        $this->turn(self::patched());
        $this->turn(self::patched(), [['eventId' => -1, 'executionSuspended' => []]]);
        $this->turn(self::patched(), [self::completed(1)]);

        self::assertSame(['B'], $this->turn(self::patched(), [['eventId' => -1, 'executionResumed' => []]]));
        self::assertSame(['C'], $this->turn(self::patched(), [self::completed(2)]));
    }

    public function testAnInstanceWhoseFirstTurnWasStalledIsStillNew(): void
    {
        $stalled = [['eventId' => -1, 'executionStalled' => ['reason' => 2]]];
        $this->history = $stalled;
        $versions = new Registry()->versionedWorkflow('W', ['' => self::steps('A'), 'v2' => self::steps('X')]);
        self::assertSame(['X'], $this->turn($versions));

        $this->history = $stalled;
        $patched = new Registry()->workflow('W', static fn(WorkflowContext $context) => $context->isPatched('b'));
        self::assertSame('true', $this->answer($patched)['actions'][0]['completeWorkflow']['result']['value']);
    }

    public function testAnInstanceWithAVersionWaitsEvenIfTheWholeWorkflowIsMissing(): void
    {
        $this->turn(new Registry()->versionedWorkflow('W', ['v1' => self::steps('A')]));

        self::assertSame(['workflowVersionNotAvailable'], $this->turn(new Registry(), [self::completed(1)]));
    }

    public function testOnlyAnInstanceWithPatchesWaitsForAWorkflowWithoutVersions(): void
    {
        $this->turn(new Registry()->workflow('W', static function (WorkflowContext $context): Generator {
            $context->isPatched('one');
            yield $context->callActivity('A');
        }));
        self::assertSame(['workflowVersionNotAvailable'], $this->turn(new Registry(), [self::completed(1)]));

        $this->history = [];
        self::assertSame(['completed'], $this->turn(new Registry()), 'A start of an unknown workflow fails');
    }

    public function testASuspendedWorkflowReportsItsPatches(): void
    {
        $this->turn(self::patched());
        $this->turn(self::patched(), [self::completed(1)]);
        $answer = $this->answer(self::patched(), [['eventId' => -1, 'executionSuspended' => []]]);

        self::assertSame([[], ['b']], [$answer['actions'], $answer['version']['patches']]);
    }

    public function testAnswersThatReplaceTheWorkflowsOwnRepeatThePatches(): void
    {
        $this->turn(self::patched());
        $this->turn(self::patched(), [self::completed(1)]);

        $item = $this->item([self::completed(2)]);
        $address = WorkItemAddress::from(WorkItemAddress::decode(new Codec(), $item));
        self::assertNotNull($address);
        $refused = $address->failed(new FailureDetails('RequestTooLarge', 'why'));
        self::assertSame(['b'], self::decode($refused->message)['version']['patches']);

        $result = new LocalExecutor(self::patched(), new NullLogger())->execute($item);
        $replaced = $result?->refused(new GrpcException(
            GrpcStatus::RESOURCE_EXHAUSTED,
            'received message larger than max',
        ));
        self::assertSame(['b'], self::decode((string) $replaced?->message)['version']['patches']);
    }

    public function testAnInstanceKeepsItsVersion(): void
    {
        $first = new Registry()->versionedWorkflow('W', ['v1' => self::steps('A', 'B')]);
        $both = new Registry()->versionedWorkflow('W', ['v1' => self::steps('A', 'B'), 'v2' => self::steps('X')]);

        self::assertSame(['A'], $this->turn($first));
        self::assertSame(['B'], $this->turn($both, [self::completed(1)]));
        $this->history = [];
        self::assertSame(['X'], $this->turn($both));
    }

    public function testAnInstanceFromBeforeTheVersionsRunsTheEmptyVersion(): void
    {
        $this->turn(new Registry()->workflow('W', self::steps('A', 'B')));
        $versioned = new Registry()->versionedWorkflow('W', ['' => self::steps('A', 'B'), '2' => self::steps('X')]);

        self::assertSame(['B'], $this->turn($versioned, [self::completed(1)]));
        $this->history = [];
        self::assertSame('2', $this->answer($versioned)['version']['name']);
    }

    /**
     * @param array<array-key, Closure> $before
     * @param array<array-key, Closure> $after
     */
    #[DataProvider('missingVersions')]
    public function testAnInstanceWithoutItsVersionWaitsForAnotherWorker(array $before, array $after): void
    {
        $this->turn(new Registry()->versionedWorkflow('W', $before));

        self::assertSame(
            ['workflowVersionNotAvailable'],
            $this->turn(new Registry()->versionedWorkflow('W', $after), [self::completed(1)]),
        );
    }

    /** @return iterable<string, array{array<array-key, Closure>, array<array-key, Closure>}> */
    public static function missingVersions(): iterable
    {
        yield 'removed' => [['v1' => self::steps('A')], ['v2' => self::steps('A')]];
        yield 'back to no versions' => [['v1' => self::steps('A')], ['' => self::steps('A')]];
        yield 'started before the versions' => [['' => self::steps('A')], ['v1' => self::steps('A')]];
    }

    public function testPatchesAndNamedVersionsDoNotMix(): void
    {
        $patched = static function (WorkflowContext $context): void {
            $context->isPatched('b');
        };
        $answer = $this->answer(new Registry()->versionedWorkflow('W', ['v1' => $patched]));

        self::assertStringContainsString(
            'Add another version',
            $answer['actions'][0]['completeWorkflow']['failureDetails']['errorMessage'],
        );
    }

    public function testAWorkflowNeedsAVersion(): void
    {
        $this->expectException(RegistryException::class);
        new Registry()->versionedWorkflow('W', []);
    }

    private static function patched(): Registry
    {
        return new Registry()->workflow('W', static function (WorkflowContext $context): Generator {
            yield $context->callActivity('A');
            if ($context->isPatched('b')) {
                yield $context->callActivity('B');
            }
            yield $context->callActivity('C');
        });
    }

    private static function steps(string ...$activities): Closure
    {
        return static function (WorkflowContext $context) use ($activities): Generator {
            foreach ($activities as $activity) {
                yield $context->callActivity($activity);
            }
        };
    }

    /** @return array<string, mixed> */
    private static function completed(int $taskId): array
    {
        return ['eventId' => -1, 'taskCompleted' => ['taskScheduledId' => $taskId]];
    }

    /**
     * Runs a turn and stores its outcome.
     *
     * @param list<array<string, mixed>> $events
     *
     * @return list<string> the activities it scheduled, or what else it answered
     */
    private function turn(Registry $registry, array $events = []): array
    {
        $new = $this->incoming($events);
        $answer = $this->answer($registry, $events);
        // Dapr stores only the patches that are new, and then drops the name
        $patches = array_slice($answer['version']['patches'] ?? [], count($this->recordedPatches()));
        $version = array_filter(['name' => $answer['version']['name'] ?? null, 'patches' => $patches]);
        $new[0]['workflowStarted'] = $version === [] ? [] : ['version' => $version];
        $names = [];
        foreach ($answer['actions'] as $action) {
            $name = $action['scheduleTask']['name'] ?? null;
            if ($name !== null) {
                $new[] = ['eventId' => $action['id'], 'taskScheduled' => ['name' => $name]];
            }
            $names[] =
                $name ?? (array_key_exists('completeWorkflow', $action) ? 'completed' : (string) array_key_last($action));
        }
        $this->history = [...$this->history, ...$new];

        return $names;
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return array<string, mixed> the decoded `WorkflowResponse`
     */
    private function answer(Registry $registry, array $events = []): array
    {
        $result = new LocalExecutor($registry, new NullLogger())->execute($this->item($events));

        return self::decode((string) $result?->message);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function item(array $events): string
    {
        return new Codec()->encode('WorkItem', ['workflowRequest' => [
            'instanceId' => 'w1',
            'pastEvents' => $this->history,
            'newEvents' => $this->incoming($events),
        ]]);
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return non-empty-list<array<string, mixed>>
     */
    private function incoming(array $events): array
    {
        $turn = ['eventId' => -1, 'timestamp' => ['seconds' => 1_800_000_000 + count($this->history), 'nanos' => 0]];
        $isNew = !array_any($this->history, static fn(array $event): bool => array_key_exists('executionStarted', $event));
        $start = $isNew ? [['eventId' => -1, 'executionStarted' => ['name' => 'W']]] : [];

        return [[...$turn, 'workflowStarted' => []], ...$start, ...$events];
    }

    /** @return list<string> */
    private function recordedPatches(): array
    {
        return array_merge(...array_map(
            static fn(array $event): array => $event['workflowStarted']['version']['patches'] ?? [],
            $this->history,
        ));
    }

    /** @return array<string, mixed> */
    private static function decode(string $message): array
    {
        return new Codec()->decode('WorkflowResponse', $message);
    }
}
