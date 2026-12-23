<?php

declare(strict_types=1);

namespace Dapr\Tests\Testing;

use Closure;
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
use Generator;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
    public function testAWorkflowRunsUntilItWaitsAndThenToItsEnd(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context, array $order): Generator {
            $number = yield $context->callActivity('Echo', $order['id']);
            $context->setCustomStatus('waiting');
            $by = yield $context->waitForExternalEvent('approved');
            yield $context->createTimer(3600);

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

    public function testOneResumeEndsASuspensionThatWasRequestedTwice(): void
    {
        $tester = new WorkflowTester(self::registry(
            static fn(WorkflowContext $context) => yield $context->waitForExternalEvent('go'),
        ));
        $workflow = $tester->start('W')->suspend()->suspend()->raiseEvent('go', 'on')->resume();

        self::assertSame(WorkflowStatus::Completed, $workflow->status());
        self::assertSame('on', $workflow->output());
    }

    public function testFakesReplaceActivitiesAndWorkflows(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => [
            yield $context->callActivity('Echo', 'real'),
            yield $context->callActivity('Charge', 5, appId: 'payments'),
            yield $context->callChildWorkflow('Ship', 'x'),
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
        $workflow = static function (WorkflowContext $context): Generator {
            $issued = $context->callActivity('Issue', as: TestedReceipt::class);
            $first = yield from $issued->await();
            $event = $context->waitForExternalEvent('paid', as: DateTimeImmutable::class);
            ['paid' => $paid] = yield $context->whenAll(['paid' => $event, 'again' => $issued]);
            $nothing = yield $context->callActivity('Nothing', as: TestedReceipt::class);

            return [$first instanceof TestedReceipt, $first === $issued->getResult(), $paid->format('Y'), $nothing];
        };
        $tester = new WorkflowTester(self::registry($workflow))
            ->fakeActivity('Nothing', static fn() => null)
            ->fakeActivity('Issue', static fn() => new TestedReceipt('r-1', new DateTimeImmutable('2026-01-01')));

        self::assertSame([true, true, '2027', null], $tester->start('W')->raiseEvent('paid', '2027-01-01')->output());
    }

    public function testAResultOfAnotherTypeIsThrownIntoTheWorkflow(): void
    {
        $workflow = static function (WorkflowContext $context): Generator {
            try {
                return yield $context->callActivity('Echo', 'text', new RetryPolicy(3, 1), as: TestedReceipt::class);
            } catch (InvalidArgumentException) {
                return 'handled';
            }
        };
        $tester = new WorkflowTester(self::registry($workflow));

        self::assertSame('handled', $tester->start('W')->output());
        self::assertCount(1, $tester->activityCalls(), 'The activity succeeded, so it is not repeated');
    }

    public function testAnUnknownTypeSchedulesNothing(): void
    {
        $workflow = static function (WorkflowContext $context): Generator {
            try {
                yield $context->callActivity('Echo', 1, as: 'Mistyped');
            } catch (InvalidArgumentException) {
                return yield $context->callActivity('Echo', 2);
            }
        };
        $tester = new WorkflowTester(self::registry($workflow));

        self::assertSame(2, $tester->start('W')->output());
        self::assertCount(1, $tester->activityCalls());
    }

    public function testRetriesWaitForTheirTimers(): void
    {
        $attempts = 0;
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => yield $context->callActivity(
            'Flaky',
            retryPolicy: new RetryPolicy(3, 60),
        )))->fakeActivity('Flaky', static function () use (&$attempts): string {
            return ++$attempts < 3 ? throw new RuntimeException('not yet') : 'third';
        });
        $workflow = $tester->start('W');
        self::assertSame(1, $attempts);

        self::assertSame('third', $workflow->finish()->output());
        self::assertCount(3, $tester->activityCalls('Flaky'));
    }

    public function testFailuresReachTheParentAndTheTest(): void
    {
        $registry = self::registry(static function (WorkflowContext $context): Generator {
            try {
                yield $context->callChildWorkflow('Child');
            } catch (TaskFailedException $failure) {
                throw new DomainException("child: {$failure->errorMessage}");
            }
        })->workflow('Child', static fn(WorkflowContext $context) => yield $context->callActivity('Missing'));
        $workflow = new WorkflowTester($registry)->start('W');

        self::assertSame(WorkflowStatus::Failed, $workflow->status());
        self::assertSame(DomainException::class, $workflow->failure()?->errorType);
        self::assertStringContainsString("Activity 'Missing' is not registered", (string) $workflow->failure()?->errorMessage);
        $this->expectExceptionMessage('has no output: it is FAILED (child:');
        $workflow->output();
    }

    public function testAnEventWaitTimesOut(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): Generator {
            try {
                return yield $context->waitForExternalEvent('go', timeoutSeconds: 10);
            } catch (ExternalEventTimeoutException) {
                return 'late';
            }
        }));

        self::assertSame('late', $tester->start('W')->finish()->output());
        self::assertSame('now', $tester->start('W')->raiseEvent('go', 'now')->output());
    }

    public function testFinishExplainsWhatIsMissing(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => yield $context->waitForExternalEvent('go')));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Does it wait for an event?');
        $tester->start('W')->finish();
    }

    public function testSuspensionHoldsTheWorkflowBack(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => yield $context->waitForExternalEvent('go')));
        $workflow = $tester->start('W')->suspend()->raiseEvent('go', 1);
        self::assertSame(WorkflowStatus::Suspended, $workflow->status());

        self::assertSame(1, $workflow->resume()->output());
        $this->expectExceptionMessage('has ended');
        $workflow->raiseEvent('go');
    }

    public function testTerminationIncludesChildWorkflows(): void
    {
        $registry = self::registry(static function (WorkflowContext $context): Generator {
            $context->scheduleNewWorkflow('Waiting', instanceId: 'free');
            yield $context->callChildWorkflow('Waiting', instanceId: 'child');
        })->workflow('Waiting', static fn(WorkflowContext $context) => yield $context->waitForExternalEvent('go'));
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
        $registry = self::registry(static function (WorkflowContext $context, int $round): Generator {
            $context->scheduleNewWorkflow('Log', $round);
            $event = yield $context->waitForExternalEvent('next');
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

    public function testAScheduledStartWaitsForItsTime(): void
    {
        $registry = self::registry(static fn(WorkflowContext $context): string => $context->scheduleNewWorkflow(
            'Later',
            startAt: $context->getCurrentDateTime()->modify('+1 hour'),
        ))->workflow('Later', static fn(): string => 'ran');
        $tester = new WorkflowTester($registry);
        $tester->start('W');
        [$later] = $tester->instances('Later');

        self::assertSame(WorkflowStatus::Pending, $later->status());
        $tester->advance(3600);
        self::assertSame('ran', $later->output());
    }

    public function testADeploymentReachesRunningWorkflows(): void
    {
        $wait = static fn(string $activity): Closure => static function (WorkflowContext $context) use ($activity): Generator {
            yield $context->waitForExternalEvent('go');

            return yield $context->callActivity('Echo', $activity);
        };
        $patched = static function (WorkflowContext $context) use ($wait): Generator {
            yield $context->waitForExternalEvent('go');

            return yield $context->callActivity('Echo', $context->isPatched('new') ? 'new' : 'old');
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

    public function testARemovedPatchStallsTheWorkflow(): void
    {
        $code = static fn(bool $isPatched): Registry => self::registry(static function (WorkflowContext $context) use ($isPatched): Generator {
            if ($isPatched) {
                $context->isPatched('new');
            }
            yield $context->waitForExternalEvent('go');
        });
        $tester = new WorkflowTester($code(true));
        $workflow = $tester->start('W');
        $tester->deploy($code(false));

        self::assertSame(WorkflowStatus::Stalled, $workflow->raiseEvent('go')->status());
        $tester->deploy($code(true));
        self::assertSame(WorkflowStatus::Completed, $workflow->status());
    }

    public function testCodeThatIsNotDeterministicFails(): void
    {
        $runs = 0;
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context) use (&$runs): Generator {
            yield $context->callActivity('Echo', 'a');
            $runs++ === 0 ? yield $context->callActivity('Echo', 'b') : yield $context->createTimer(1);
        }));

        self::assertStringContainsString('NonDeterministic', (string) $tester->start('W')->failure()?->errorType);
    }

    public function testResultsOfAnEarlierGenerationAreDropped(): void
    {
        $registry = self::registry(static function (WorkflowContext $context, int $round): Generator {
            $echo = array_map(static fn(string $name) => $context->callActivity('Echo', "{$name}{$round}"), ['a', 'b']);
            $child = $context->callChildWorkflow('Slow', $round, instanceId: "slow-{$round}");
            if ($round === 1) {
                yield $context->whenAny($echo);
                $context->continueAsNew(2);
            }

            return [...yield $context->whenAll($echo), yield $child];
        })->workflow('Slow', static function (WorkflowContext $context, int $round): Generator {
            yield $context->createTimer(60 * $round);

            return "slow {$round}";
        });
        $tester = new WorkflowTester($registry);

        self::assertSame(['a2', 'b2', 'slow 2'], $tester->start('W', 1)->finish()->output());
    }

    public function testAFailedAssertionInAFakeFailsTheTest(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): Generator {
            try {
                yield $context->callActivity('Charge', 5);
            } catch (TaskFailedException) {
                return 'refunded';
            }
        }))->fakeActivity('Charge', static function (ActivityContext $context, int $amount): void {
            self::assertSame(99, $amount);
        });

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $tester->start('W');
    }

    public function testAFailedAssertionInAFakeWorkflowWithStepsFailsTheTest(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): Generator {
            try {
                yield $context->callChildWorkflow('Child');
            } catch (TaskFailedException) {
                return 'handled';
            }
        }))->fakeWorkflow('Child', static function (WorkflowContext $context): Generator {
            self::assertSame('other', yield $context->callActivity('Echo', 'log'));
        });

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $tester->start('W');
    }

    public function testEveryAppHasItsOwnInstanceIds(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): Generator {
            return yield $context->callChildWorkflow('Remote', instanceId: $context->getInstanceId(), appId: 'shop');
        }))->fakeWorkflow('Remote', static fn(WorkflowContext $context) => yield $context->callActivity('Pack'))
            ->fakeActivity('Pack', static fn(): string => 'packed');

        self::assertSame('packed', $tester->start('W', instanceId: 'order-1')->output());
        self::assertSame(['order-1', 'order-1'], array_column($tester->instances(), 'id'));
        self::assertSame('shop', $tester->activityCalls('Pack')[0]->appId, 'A task stays in the app of its workflow');
    }

    public function testAnAutomaticInstanceIdIsNeverInUse(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => yield $context->waitForExternalEvent('go')));
        $tester->start('W', instanceId: 'workflow-2');

        self::assertSame('workflow-3', $tester->start('W')->id);
    }

    public function testEveryExecutionHasItsOwnIdempotencyKeys(): void
    {
        $keys = [];
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => yield $context->callActivity('Key')))
            ->fakeActivity('Key', static function (ActivityContext $context) use (&$keys): void {
                $keys[] = $context->getTaskExecutionId();
            });
        $tester->start('W', instanceId: 'same');
        $tester->start('W', instanceId: 'same');

        self::assertCount(2, array_unique($keys));
    }

    public function testAFakeMayRaiseAnEvent(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): Generator {
            yield $context->whenAll([$context->callActivity('Ask'), $context->callActivity('Echo', 'log')]);

            return yield $context->waitForExternalEvent('approved');
        }));
        $tester->fakeActivity('Ask', static function () use ($tester): void {
            $tester->instances('W')[0]->raiseEvent('approved', 'yes');
        });

        self::assertSame('yes', $tester->start('W')->output());
        self::assertSame(['Ask', 'Echo'], array_column($tester->activityCalls(), 'name'));
    }

    public function testAnInstanceIdInUseFailsTheChildButNotTheStart(): void
    {
        $registry = self::registry(static function (WorkflowContext $context): Generator {
            $context->scheduleNewWorkflow('Waiting', instanceId: 'taken');
            $context->scheduleNewWorkflow('Waiting', instanceId: 'taken');
            try {
                yield $context->callChildWorkflow('Waiting', instanceId: 'taken');
            } catch (TaskFailedException $failure) {
                return $failure->errorType;
            }
        })->workflow('Waiting', static fn(WorkflowContext $context) => yield $context->waitForExternalEvent('go'));
        $tester = new WorkflowTester($registry);

        self::assertSame('WorkflowInstanceAlreadyExists', $tester->start('W')->output());
        $this->expectExceptionMessage('is running already');
        $tester->start('Waiting', instanceId: 'taken');
    }

    public function testAnEventWakesAWorkflowThatIsScheduledForLater(): void
    {
        $registry = self::registry(static fn(WorkflowContext $context): string => $context->scheduleNewWorkflow(
            'Later',
            startAt: $context->getCurrentDateTime()->modify('+1 hour'),
        ))->workflow('Later', static fn(WorkflowContext $context) => yield $context->waitForExternalEvent('go'));
        $tester = new WorkflowTester($registry);
        $tester->start('W');

        self::assertSame(1, $tester->instances('Later')[0]->raiseEvent('go', 1)->output());
        self::assertCount(2, $tester->advance(7200)->instances());
    }

    public function testAStalledWorkflowRejectsEventsButMayContinueAsNew(): void
    {
        $code = static fn(bool $isPatched): Registry => self::registry(static function (WorkflowContext $context, int $round) use ($isPatched): Generator {
            if ($isPatched) {
                $context->isPatched('new');
            }
            $event = yield $context->waitForExternalEvent('next');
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
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => yield $context->callActivity('Echo', appId: 'shop')));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Activity 'Echo' runs in the app 'shop'");
        $tester->start('W');
    }

    public function testTimeCannotGoBack(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WorkflowTester(new Registry())->advance(-1);
    }

    public function testALongLoopWithoutContinueAsNewIsReported(): void
    {
        $tester = new WorkflowTester(self::registry(static function (WorkflowContext $context): Generator {
            while (true) {
                yield $context->createTimer(60);
            }
        }));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('continueAsNew()');
        $tester->start('W')->finish();
    }

    public function testALargeFanOutIsFast(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => count(yield $context->whenAll(
            array_map(static fn(int $id) => $context->callActivity('Echo', $id), range(1, 400)),
        ))));
        $began = hrtime(true);

        self::assertSame(400, $tester->start('W')->output());
        self::assertLessThan(3.0, (hrtime(true) - $began) / 1e9);
    }

    public function testAnEndlessLoopIsReported(): void
    {
        $tester = new WorkflowTester(self::registry(static fn(WorkflowContext $context) => $context->continueAsNew(null)));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('endless loop');
        $tester->start('W');
    }

    private static function registry(Closure $workflow): Registry
    {
        return new Registry()
            ->workflow('W', $workflow)
            ->activity('Echo', static fn(ActivityContext $context, mixed $input): mixed => $input);
    }
}
