<?php

declare(strict_types=1);

use Dapr\Testing\WorkflowTester;
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\ExternalEventTimeoutException;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\TaskFailedException;
use Dapr\Workflow\Runtime\WorkflowContext;
use Dapr\Workflow\WorkflowStatus;
use PHPUnit\Framework\TestCase;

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

        self::assertSame([WorkflowStatus::RUNNING, 'waiting', 'order-a'], [$order->status(), $order->customStatus(), $order->id]);
        $order->raiseEvent('Approved', 'ada');
        self::assertSame(WorkflowStatus::RUNNING, $tester->advance(3599.5)->instances()[0]->status());
        self::assertSame(WorkflowStatus::COMPLETED, $tester->advance(new DateInterval('PT1S'))->instances()[0]->status());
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

        self::assertSame(WorkflowStatus::FAILED, $workflow->status());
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
        self::assertSame(WorkflowStatus::SUSPENDED, $workflow->status());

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

        self::assertSame(WorkflowStatus::PENDING, $later->status());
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
        self::assertSame(WorkflowStatus::STALLED, $workflow->raiseEvent('go')->status());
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

        self::assertSame(WorkflowStatus::STALLED, $workflow->raiseEvent('go')->status());
        $tester->deploy($code(true));
        self::assertSame(WorkflowStatus::COMPLETED, $workflow->status());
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
