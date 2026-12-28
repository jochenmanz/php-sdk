<?php

declare(strict_types=1);

namespace Dapr\Tests\Testing;

use Closure;
use Dapr\Testing\Internal\TestClock;
use Dapr\Testing\Internal\TestedApp;
use Dapr\Testing\Internal\TestedWorkflows;
use Dapr\Testing\Internal\WorkflowActions;
use Dapr\Testing\Internal\WorkflowEngine;
use Dapr\Testing\WorkflowTester;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Registry;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use Dapr\Workflow\WorkflowStatus;
use DateInterval;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final readonly class TestedReceipt
{
    public function __construct(
        public string $number,
        public DateTimeImmutable $at,
    ) {}
}

/**
 * The tester that users write workflow tests with.
 */
class WorkflowTesterTest extends TestCase
{
    public function testTimersFireInTheOrderOfTheirTime(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): array {
            $began = $context->getCurrentDateTime()->getTimestamp();
            $timers = array_map($context->createTimer(...), ['slow' => 30, 'quick' => 10, 'middle' => 20]);
            $fired = [];
            while ($timers !== []) {
                $name = array_search($context->whenAny($timers)->await(), $timers, true);
                $fired[$name] = $context->getCurrentDateTime()->getTimestamp() - $began;
                unset($timers[$name]);
            }

            return $fired;
        }));

        self::assertSame(['quick' => 10, 'middle' => 20, 'slow' => 30], $tester->start('W')->finish()->output());
    }

    #[TestWith([-1])]
    #[TestWith([-0.5])]
    public function testTimeCannotGoBack(int|float $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WorkflowTester(self::registry(static fn(): null => null))->advance($seconds);
    }

    public function testEveryStartGetsAnIdOfItsOwn(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context): string => $context->getInstanceId()));
        $ids = [];
        foreach ([null, 'workflow-3', null, null] as $chosen) {
            $ids[] = $tester->start('W', instanceId: $chosen)->output();
        }

        self::assertCount(4, array_unique($ids));
    }

    /** Dapr hands over what the ended run has received and not used. */
    public function testEventsThatArriveWhileAWorkflowContinuesAsNewAreKept(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context, int $round): array {
            if ($round === 1) {
                $context->callActivity('Ask')->await();
                $context->continueAsNew(2);
            }

            return [$context->waitForExternalEvent('b')->await(), $context->waitForExternalEvent('a')->await()];
        }));
        $tester->fakeActivity('Ask', static function () use ($tester): void {
            $tester->instances('W')[0]->raiseEvent('a', 1)->raiseEvent('b', 2);
        });

        self::assertSame([2, 1], $tester->start('W', 1)->output());
    }

    public function testFinishTellsThatAWorkflowIsStalled(): void
    {
        $versions = static fn(string $version): Registry => new Registry()->versionedWorkflow('W', [
            $version => static fn(WorkflowContext $context) => $context->waitForExternalEvent('go')->await(),
        ]);
        $tester = new WorkflowTester($versions('v1'));
        $workflow = $tester->start('W');
        $tester->deploy($versions('v2'));
        $workflow->raiseEvent('go');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is stalled');
        $workflow->finish();
    }

    public function testAWorkflowRunsUntilItWaitsAndThenToItsEnd(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context, array $order): mixed {
            $number = $context->callActivity('Echo', $order['id'])->await();
            $context->setCustomStatus('waiting');
            $by = $context->waitForExternalEvent('approved')->await();
            $context->createTimer(3600)->await();

            return new TestedReceipt("{$number}-{$by}", $context->getCurrentDateTime());
        }), new DateTimeImmutable('2026-01-01T00:00:00Z'));
        $order = $tester->start('W', ['id' => 'a'], 'order-a');

        self::assertSame([WorkflowStatus::Running, 'waiting', 'order-a'], [$order->status(), $order->customStatus(), $order->id]);
        $order->raiseEvent('Approved', 'ada');
        self::assertSame(WorkflowStatus::Running, $tester->advance(3599.5)->instances()[0]->status());
        self::assertSame(WorkflowStatus::Completed, $tester->advance(new DateInterval('PT1S'))->instances()[0]->status());
        self::assertEquals(
            new TestedReceipt('a-ada', new DateTimeImmutable('2026-01-01T01:00:00Z')),
            $order->output(TestedReceipt::class),
        );
        $call = $tester->activityCalls()[0];
        self::assertSame(['Echo', 'a', 'order-a'], [$call->name, $call->input, $call->workflowId]);
    }

    public function testFakesReplaceActivitiesAndWorkflows(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => [
            $context->callActivity('Echo', 'real')->await(),
            $context->callActivity('Charge', 5, appId: 'payments')->await(),
            $context->callChildWorkflow('Ship', 'x')->await(),
        ]))
            ->fakeActivity('Echo', static fn(ActivityContext $context, string $input): string => "fake {$input}")
            ->fakeActivity('Charge', static fn(): string => 'charged')
            ->fakeWorkflow('Ship', static fn(WorkflowContext $context, string $input): string => "shipped {$input}");

        self::assertSame(['fake real', 'charged', 'shipped x'], $tester->start('W')->output());
        [$charge] = $tester->activityCalls('Charge');
        self::assertSame([5, 'payments'], [$charge->input, $charge->appId]);
        self::assertCount(1, $tester->instances('Ship'));
    }

    public function testAStepReturnsTheTypeThatTheWorkflowNames(): void
    {
        $workflow = static function (WorkflowContext $context): mixed {
            $issued = $context->callActivity('Issue', as: TestedReceipt::class);
            $first = $issued->await();
            $event = $context->waitForExternalEvent('paid', as: DateTimeImmutable::class);
            ['paid' => $paid] = $context->whenAll(['paid' => $event, 'again' => $issued])->await();
            $nothing = $context->callActivity('Nothing', as: TestedReceipt::class)->await();

            return [$first instanceof TestedReceipt, $first === $issued->getResult(), $paid->format('Y'), $nothing];
        };
        $tester = new WorkflowTester(self::registry($workflow))
            ->fakeActivity('Nothing', static fn() => null)
            ->fakeActivity('Issue', static fn() => new TestedReceipt('r-1', new DateTimeImmutable('2026-01-01')));

        self::assertSame([true, true, '2027', null], $tester->start('W')->raiseEvent('paid', '2027-01-01')->output());
    }

    public function testAWrongTypeIsThrownIntoTheWorkflowAndRepeatsNothing(): void
    {
        $workflow = static function (WorkflowContext $context): array {
            $caught = [];
            foreach (['Mistyped', TestedReceipt::class] as $type) {
                try {
                    $context->callActivity('Echo', $type, new RetryPolicy(3, 1), as: $type)->await();
                } catch (InvalidArgumentException) {
                    $caught[] = $type;
                }
            }

            return $caught;
        };
        $tester = new WorkflowTester(self::registry($workflow));

        self::assertSame(['Mistyped', TestedReceipt::class], $tester->start('W')->output());
        self::assertSame(
            [TestedReceipt::class],
            array_column($tester->activityCalls(), 'input'),
            'A type that does not exist runs nothing. An activity that has succeeded does not run again.',
        );
    }

    public function testRetriesWaitForTheirTimers(): void
    {
        $attempts = 0;
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => $context->callActivity(
            'Flaky',
            retryPolicy: new RetryPolicy(3, 60),
        )->await()))->fakeActivity('Flaky', static function () use (&$attempts): string {
            return ++$attempts < 3 ? throw new RuntimeException('not yet') : 'third';
        });
        $workflow = $tester->start('W');
        self::assertSame(1, $attempts);

        self::assertSame('third', $workflow->finish()->output());
        self::assertCount(3, $tester->activityCalls('Flaky'));
    }

    public function testFailuresReachTheParentAndTheTest(): void
    {
        $registry = self::registry(static function (WorkflowContext $context): void {
            try {
                $context->callChildWorkflow('Child')->await();
            } catch (TaskFailedException $failure) {
                throw new DomainException("child: {$failure->errorMessage}");
            }
        })->workflow('Child', static fn(WorkflowContext $context) => $context->callActivity('Missing')->await());
        $workflow = new WorkflowTester($registry)->start('W');

        self::assertSame(WorkflowStatus::Failed, $workflow->status());
        self::assertSame(DomainException::class, $workflow->failure()?->errorType);
        self::assertStringContainsString("Activity 'Missing' is not registered", (string) $workflow->failure()?->errorMessage);
        $this->expectExceptionMessage('has no output: it is FAILED (child:');
        $workflow->output();
    }

    public function testAnEventWaitTimesOut(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): mixed {
            try {
                return $context->waitForExternalEvent('go', timeoutSeconds: 10)->await();
            } catch (ExternalEventTimeoutException) {
                return 'late';
            }
        }));

        self::assertSame('late', $tester->start('W')->finish()->output());
        self::assertSame('now', $tester->start('W')->raiseEvent('go', 'now')->output());
    }

    public function testFinishExplainsWhatIsMissing(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => $context->waitForExternalEvent('go')->await()));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Does it wait for an event?');
        $tester->start('W')->finish();
    }

    public function testSuspensionHoldsTheWorkflowBack(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => $context->waitForExternalEvent('go')->await()));
        self::assertSame(WorkflowStatus::Running, $tester->start('W')->suspend()->resume()->status());
        $workflow = $tester->start('W')->suspend()->suspend()->raiseEvent('go', 1);
        self::assertSame(WorkflowStatus::Suspended, $workflow->status());

        self::assertSame(1, $workflow->resume()->output(), 'One resume ends both');
        $this->expectExceptionMessage('has ended');
        $workflow->raiseEvent('go');
    }

    public function testTerminationIncludesChildWorkflows(): void
    {
        $registry = self::registry(static function (WorkflowContext $context): void {
            $context->scheduleNewWorkflow('Waiting', instanceId: 'free');
            $context->callChildWorkflow('Waiting', instanceId: 'child')->await();
        })->workflow('Waiting', static fn(WorkflowContext $context) => $context->waitForExternalEvent('go')->await());
        $tester = new WorkflowTester($registry);
        $tester->start('W', instanceId: 'parent')->terminate();

        $statuses = [];
        foreach ($tester->instances() as $instance) {
            $statuses[$instance->id] = $instance->status()->value;
        }
        self::assertSame(['parent' => 'TERMINATED', 'free' => 'RUNNING', 'child' => 'TERMINATED'], $statuses);
    }

    public function testContinueAsNewKeepsEventsAndStartedWorkflows(): void
    {
        $registry = self::registry(static function (WorkflowContext $context, int $round): mixed {
            $context->scheduleNewWorkflow('Log', $round);
            $event = $context->waitForExternalEvent('next')->await();
            if ($round < 3) {
                $context->continueAsNew($round + 1);
            }

            return $event;
        })->workflow('Log', static fn(WorkflowContext $context, int $round): int => $round);
        $tester = new WorkflowTester($registry);
        $workflow = $tester->start('W', 1)->raiseEvent('next', 'a')->raiseEvent('next', 'b')->raiseEvent('next', 'c');

        self::assertSame('c', $workflow->output());
        self::assertSame([1, 2, 3], array_map(static fn($log) => $log->output(), $tester->instances('Log')));
    }

    public function testAScheduledStartWaitsForItsTimeOrForAnEvent(): void
    {
        $registry = self::registry(static function (WorkflowContext $context): void {
            foreach (['on time', 'woken'] as $id) {
                $context->scheduleNewWorkflow('Later', instanceId: $id, startAt: $context->getCurrentDateTime()->modify('+1 hour'));
            }
        })->workflow('Later', static fn(WorkflowContext $context) => $context->getInstanceId());
        $tester = new WorkflowTester($registry);
        $tester->start('W');
        [$onTime, $woken] = $tester->instances('Later');

        self::assertSame('woken', $woken->raiseEvent('go')->output());
        self::assertSame(WorkflowStatus::Pending, $onTime->status());
        $tester->advance(3600);
        self::assertSame('on time', $onTime->output());
    }

    public function testADeploymentReachesRunningWorkflows(): void
    {
        $wait = static fn(string $activity): Closure => static function (WorkflowContext $context) use ($activity): mixed {
            $context->waitForExternalEvent('go')->await();

            return $context->callActivity('Echo', $activity)->await();
        };
        $patched = static function (WorkflowContext $context) use ($wait): mixed {
            $context->waitForExternalEvent('go')->await();

            return $context->callActivity('Echo', $context->isPatched('new') ? 'new' : 'old')->await();
        };
        $tester = new WorkflowTester(self::registry($wait('old')));
        $workflow = $tester->start('W');
        $tester->deploy(self::registry($patched));
        self::assertSame('new', $workflow->raiseEvent('go')->output());

        $echo = static fn(): Registry => new Registry()->activity('Echo', static fn(ActivityContext $_, string $text) => $text);
        $tester = new WorkflowTester($echo()->versionedWorkflow('W', ['v1' => $wait('one')]));
        $workflow = $tester->start('W');
        $tester->deploy($echo()->versionedWorkflow('W', ['v2' => $wait('two')]));
        self::assertSame(WorkflowStatus::Stalled, $workflow->raiseEvent('go')->status());
        $tester->deploy($echo()->versionedWorkflow('W', ['v1' => $wait('one'), 'v2' => $wait('two')]));
        self::assertSame('one', $workflow->output());
        self::assertSame('two', $tester->start('W')->raiseEvent('go')->output());
    }

    public function testCodeThatIsNotDeterministicFails(): void
    {
        $runs = 0;
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context) use (&$runs): void {
            $context->callActivity('Echo', 'a')->await();
            $runs++ === 0 ? $context->callActivity('Echo', 'b')->await() : $context->createTimer(1)->await();
        }));

        self::assertStringContainsString('NonDeterministic', (string) $tester->start('W')->failure()?->errorType);
    }

    public function testResultsOfAnEarlierGenerationAreDropped(): void
    {
        $registry = self::registry(static function (WorkflowContext $context, int $round): mixed {
            $echo = array_map(static fn(string $name) => $context->callActivity('Echo', "{$name}{$round}"), ['a', 'b']);
            $child = $context->callChildWorkflow('Slow', $round, instanceId: "slow-{$round}");
            if ($round === 1) {
                $context->whenAny($echo)->await();
                $context->continueAsNew(2);
            }

            return [...$context->whenAll($echo)->await(), $child->await()];
        })->workflow('Slow', static function (WorkflowContext $context, int $round): mixed {
            $context->createTimer(60 * $round)->await();

            return "slow {$round}";
        });
        $tester = new WorkflowTester($registry);

        self::assertSame(['a2', 'b2', 'slow 2'], $tester->start('W', 1)->finish()->output());
    }

    /** @return iterable<string, array{Closure(WorkflowTester, Closure): WorkflowTester}> */
    public static function fakes(): iterable
    {
        yield 'activity' => [static fn(WorkflowTester $tester, Closure $fake): WorkflowTester => $tester->fakeActivity('Charge', $fake)];
        yield 'child workflow' => [static fn(WorkflowTester $tester, Closure $fake): WorkflowTester => $tester->fakeWorkflow('Charge', $fake)];
    }

    /** @param Closure(WorkflowTester, Closure): WorkflowTester $fake */
    #[DataProvider('fakes')]
    public function testAFailedAssertionInAFakeFailsTheTestEvenIfTheWorkflowCatchesIt(Closure $fake): void
    {
        $tester = $fake(new WorkflowTester(self::registry(static function (WorkflowContext $context): string {
            foreach ([$context->callActivity(...), $context->callChildWorkflow(...)] as $call) {
                try {
                    $call('Charge', 5)->await();
                } catch (TaskFailedException) {
                    continue;
                }
            }

            return 'refunded';
        })), static function (mixed $_, int $amount): void {
            self::assertSame(99, $amount);
        });

        $this->expectException(ExpectationFailedException::class);
        $tester->start('W');
    }

    public function testEveryAppHasItsOwnInstanceIds(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): mixed {
            return $context->callChildWorkflow('Remote', instanceId: $context->getInstanceId(), appId: 'shop')->await();
        }))->fakeWorkflow('Remote', static fn(WorkflowContext $context) => $context->callActivity('Pack')->await())
            ->fakeActivity('Pack', static fn(): string => 'packed');

        self::assertSame('packed', $tester->start('W', instanceId: 'order-1')->output());
        self::assertSame(['order-1', 'order-1'], array_column($tester->instances(), 'id'));
        self::assertSame('shop', $tester->activityCalls('Pack')[0]->appId, 'A task stays in the app of its workflow');
    }

    public function testEveryExecutionHasItsOwnIdempotencyKeys(): void
    {
        $keys = [];
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => $context->callActivity('Key')->await()))
            ->fakeActivity('Key', static function (ActivityContext $context) use (&$keys): void {
                $keys[] = $context->getTaskExecutionId();
                self::assertSame('same', $context->getInstanceId());
            });
        $tester->start('W', instanceId: 'same');
        $tester->start('W', instanceId: 'same');

        self::assertCount(2, array_unique($keys));
    }

    public function testRandomIdsRepeatInNoGeneration(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context, array $ids): array {
            $id = $context->getRandomId('payment');
            $ids = [...$ids, $context->callActivity('Echo', $id)->await()];
            self::assertSame($id, end($ids), 'A replay gets the same ID.');
            if (count($ids) < 3) {
                $context->continueAsNew($ids);
            }

            return $ids;
        }));

        self::assertCount(3, array_unique($tester->start('W', [])->output()));
    }

    public function testAStepGetsItsInputAsItWasAtTheCall(): void
    {
        $attempts = 0;
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): void {
            $order = new stdClass();
            try {
                foreach (['book', 'pen'] as $order->item) {
                    $context->callActivity('Pack', $order);
                }
                $order->item = 'cup';
                $context->scheduleNewWorkflow('Audit', $order);
                $context->setCustomStatus($order);
                $order->item = 'pot';
                $retried = $context->callActivity('Charge', $order, new RetryPolicy(2, 1));
                $child = $context->callChildWorkflow('Audit', $order);
                $order->item = 'changed later';
                $context->whenAll([$retried, $child])->await();
            } finally {
                $order->item = 'closed';
            }
        })->workflow('Audit', static fn(WorkflowContext $_, array $order): string => $order['item']))
            ->fakeActivity('Pack', static fn() => null)
            ->fakeActivity('Charge', static function () use (&$attempts): void {
                $attempts++ > 0 ?: throw new RuntimeException('not yet');
            });
        $workflow = $tester->start('W');
        self::assertSame(['item' => 'cup'], $workflow->customStatus());
        $workflow->finish();

        $items = static fn(string $activity): array => array_map(static fn($call) => $call->input['item'], $tester->activityCalls($activity));
        self::assertSame([['book', 'pen'], ['pot', 'pot']], [$items('Pack'), $items('Charge')]);
        self::assertSame(['cup', 'pot'], array_map(static fn($audit) => $audit->output(), $tester->instances('Audit')));
    }

    public function testAFailedWorkflowKeepsItsStatus(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): never {
            $context->setCustomStatus('charging');
            throw new RuntimeException('no funds');
        }));
        $workflow = $tester->start('W');

        self::assertSame([WorkflowStatus::Failed, 'charging'], [$workflow->status(), $workflow->customStatus()]);
    }

    /**
     * An activity in another language, or one that takes an array, reads the text itself.
     */
    public function testDatesAndDurationsTravelAsText(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => $context->callActivity('Echo', [
            'due' => new DateTimeImmutable('2026-01-02T03:04:05+01:00'),
            'grace' => new DateInterval('PT1H'),
        ])->await()));

        self::assertSame(['due' => '2026-01-02T03:04:05.000000+01:00', 'grace' => 'P0Y0M0DT1H0M0S'], $tester->start('W')->output());
    }

    public function testAFakeMayRaiseAnEvent(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): mixed {
            $context->whenAll([$context->callActivity('Ask'), $context->callActivity('Echo', 'log')])->await();

            return $context->waitForExternalEvent('approved')->await();
        }));
        $tester->fakeActivity('Ask', static function () use ($tester): void {
            $tester->instances('W')[0]->raiseEvent('approved', 'yes');
        });

        self::assertSame('yes', $tester->start('W')->output());
        self::assertSame(['Ask', 'Echo'], array_column($tester->activityCalls(), 'name'));
    }

    public function testAnInstanceIdInUseFailsTheChildButNotTheStart(): void
    {
        $registry = self::registry(static function (WorkflowContext $context): mixed {
            $context->scheduleNewWorkflow('Waiting', instanceId: 'taken');
            $context->scheduleNewWorkflow('Waiting', instanceId: 'taken');
            try {
                $context->callChildWorkflow('Waiting', instanceId: 'taken')->await();
            } catch (TaskFailedException $failure) {
                return $failure->errorType;
            }
        })->workflow('Waiting', static fn(WorkflowContext $context) => $context->waitForExternalEvent('go')->await());
        $tester = new WorkflowTester($registry);

        self::assertSame('WorkflowInstanceAlreadyExists', $tester->start('W')->output());
        $this->expectExceptionMessage('is running already');
        $tester->start('Waiting', instanceId: 'taken');
    }

    public function testAStalledWorkflowRejectsEventsButMayContinueAsNew(): void
    {
        $code = static fn(bool $isPatched): Registry => self::registry(static function (WorkflowContext $context, int $round) use ($isPatched): mixed {
            if ($isPatched) {
                $context->isPatched('new');
            }
            $event = $context->waitForExternalEvent('next')->await();
            if ($event === 'again') {
                $context->continueAsNew($round + 1);
            }

            return $round;
        });
        $tester = new WorkflowTester($code(true));
        [$loop, $other] = [$tester->start('W', 1), $tester->start('W', 1)];
        $tester->deploy($code(false));
        self::assertSame(2, $loop->raiseEvent('next', 'again')->raiseEvent('next', 'end')->output());

        self::assertSame(WorkflowStatus::Stalled, $other->raiseEvent('next', 'end')->status());
        $this->expectExceptionMessage('Deploy the version or the patch');
        $other->raiseEvent('next');
    }

    public function testACallToAnotherAppNeedsAFake(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => $context->callActivity('Echo', appId: 'shop')->await()));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Activity 'Echo' runs in the app 'shop'");
        $tester->start('W');
    }

    public function testAWorkflowOfAnotherAppNeedsAFake(): void
    {
        $refused = [];
        foreach ([
            static fn(WorkflowContext $context) => $context->callChildWorkflow('Remote', appId: 'shop')->await(),
            static fn(WorkflowContext $context) => $context->scheduleNewWorkflow('Remote', appId: 'shop'),
        ] as $workflow) {
            try {
                new WorkflowTester(self::registry($workflow))->start('W');
            } catch (LogicException $failure) {
                $refused[] = $failure->getMessage();
            }
        }

        self::assertSame(array_fill(0, 2, "Workflow 'Remote' runs in the app 'shop'. Give the tester a fake of it."), $refused);
    }

    /** @return iterable<string, array{Closure(WorkflowContext): mixed, string}> */
    public static function endlessLoops(): iterable
    {
        yield 'each generation is short' => [
            static fn(WorkflowContext $context) => $context->continueAsNew(null),
            'keep running without waiting for anything',
        ];
        yield 'the history grows' => [
            static function (WorkflowContext $context): never {
                while (true) {
                    $context->callActivity('Echo')->await();
                }
            },
            "'W' took 10 turns",
        ];
    }

    #[DataProvider('endlessLoops')]
    public function testAnEndlessLoopIsReported(Closure $workflow, string $message): void
    {
        $clock = new TestClock(new DateTimeImmutable());
        $app = new TestedApp(self::registry($workflow));
        $workflows = new TestedWorkflows($clock);
        $engine = new WorkflowEngine($app, $workflows, new WorkflowActions($app, $workflows, $clock), $clock, mostTurns: 10, mostTurnsAtOnce: 30);
        $workflows->start('W', null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $engine->run();
    }

    private static function registry(Closure $workflow): Registry
    {
        return new Registry()
            ->workflow('W', $workflow)
            ->activity('Echo', static fn(ActivityContext $context, mixed $input): mixed => $input);
    }
}
