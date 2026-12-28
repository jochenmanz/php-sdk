<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Worker;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemKind;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\NonRetriableException;
use Dapr\Workflow\Registry;
use Dapr\Workflow\NotRegisteredException;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use DomainException;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;

/**
 * Verifies work items as encoded by the sidecar and the corresponding worker responses.
 */
class LocalExecutorTest extends TestCase
{
    private const int START = 1_767_225_600; // 2026-01-01T00:00:00Z

    public function testATurnSchedulesWhatTheWorkflowAsksFor(): void
    {
        $registry = new Registry()->workflow('Checkout', static function (WorkflowContext $context, array $order) {
            $context->setCustomStatus('charging');
            $context->whenAll([
                $context->callActivity('Charge', $order),
                $context->callChildWorkflow('Fulfil', instanceId: 'child-1'),
                $context->createTimer(1.5),
                $context->waitForExternalEvent('approved', 60),
            ])->await();
        });

        $answer = $this->turn($registry, [], [$this->event(-1, 0, 'workflowStarted', []), $this->started('{"id":"ü"}')]);

        self::assertSame('checkout-1', $answer['instanceId']);
        self::assertSame('token', $answer['completionToken']);
        self::assertSame(['value' => '"charging"'], $answer['customStatus']);
        [$charge, $child, $timer, $event] = $answer['actions'];
        self::assertSame([1, 2, 3, 4], array_column($answer['actions'], 'id'));
        self::assertSame('Charge', $charge['scheduleTask']['name']);
        self::assertSame(['id' => 'ü'], json_decode($charge['scheduleTask']['input']['value'], true));
        self::assertNotSame('', $charge['scheduleTask']['taskExecutionId']);
        self::assertSame(['child-1', 'Fulfil'], [
            $child['createChildWorkflow']['instanceId'],
            $child['createChildWorkflow']['name'],
        ]);
        self::assertArrayNotHasKey('retryParentInstanceInfo', $child['createChildWorkflow']);
        self::assertSame(['seconds' => self::START + 1, 'nanos' => 500_000_000], $timer['createTimer']['fireAt']);
        self::assertArrayHasKey('createTimer', $timer['createTimer']);
        self::assertArrayNotHasKey('name', $timer['createTimer']);
        self::assertSame(['name' => 'approved'], $event['createTimer']['externalEvent']);
    }

    public function testATurnReplaysItsHistoryAndCompletes(): void
    {
        $registry = new Registry()->workflow('Checkout', static function (WorkflowContext $context) {
            $charged = $context->callActivity('Charge')->await();
            $context->createTimer(5)->await();
            $child = $context->callChildWorkflow('Fulfil', instanceId: 'child-1')->await();
            $event = $context->waitForExternalEvent('approved')->await();

            return [$charged, $child, $event, $context->getCurrentDateTime()->format('H:i:s.u')];
        });

        $answer = $this->turn($registry, [
            $this->started(),
            $this->event(1, 0, 'taskScheduled', ['name' => 'Charge']),
            $this->event(-1, 1, 'taskCompleted', ['taskScheduledId' => 1, 'result' => ['value' => '"receipt"']]),
            $this->event(2, 1, 'timerCreated', []),
            $this->event(-1, 6, 'timerFired', ['timerId' => 2]),
            $this->event(3, 6, 'childWorkflowInstanceCreated', ['instanceId' => 'child-1', 'name' => 'Fulfil']),
            $this->event(-1, 7, 'childWorkflowInstanceCompleted', ['taskScheduledId' => 3, 'result' => ['value' => '{"ok":true}']]),
        ], [
            $this->event(-1, 9, 'eventRaised', ['name' => 'approved', 'input' => ['value' => '7']], nanos: 123_456_789),
        ]);

        self::assertCount(1, $answer['actions']);
        self::assertSame(1, $answer['actions'][0]['completeWorkflow']['workflowStatus']);
        self::assertSame(
            ['receipt', ['ok' => true], 7, '00:00:09.123456'],
            json_decode($answer['actions'][0]['completeWorkflow']['result']['value'], true),
        );
    }

    public function testRetriesNameTheirTimerAndTheirFirstAttempt(): void
    {
        $retry = new RetryPolicy(3, 2);
        $registry = new Registry()
            ->workflow('Checkout', static fn(WorkflowContext $context) => $context->callActivity('Charge', retryPolicy: $retry)->await())
            ->workflow('Parent', static fn(WorkflowContext $context) => $context->callChildWorkflow('Fulfil', retryPolicy: $retry)->await());

        $timer = $this->turn($registry, [
            $this->started(),
            $this->event(1, 0, 'taskScheduled', ['name' => 'Charge', 'taskExecutionId' => 'tx-1']),
        ], [$this->failed('taskFailed', 1, 10)])['actions'][0]['createTimer'];
        self::assertSame(['Charge-retry', ['taskExecutionId' => 'tx-1']], [$timer['name'], $timer['activityRetry']]);
        self::assertSame(self::START + 12, $timer['fireAt']['seconds'], 'Two seconds after the failure');

        $first = $this->turn($registry, [], [$this->started(name: 'Parent')])['actions'][0]['createChildWorkflow'];
        $past = [
            $this->started(name: 'Parent'),
            $this->event(1, 0, 'childWorkflowInstanceCreated', ['instanceId' => $first['instanceId'], 'name' => 'Fulfil']),
            $this->failed('childWorkflowInstanceFailed', 1, 10),
        ];
        $timer = $this->turn($registry, [], $past)['actions'][0]['createTimer'];
        self::assertSame(['instanceId' => $first['instanceId']], $timer['childWorkflowRetry']);

        $second = $this->turn($registry, [...$past, $this->event(2, 10, 'timerCreated', [])], [
            $this->event(-1, 12, 'timerFired', ['timerId' => 2]),
        ])['actions'][0]['createChildWorkflow'];
        self::assertSame(['instanceID' => $first['instanceId']], $second['retryParentInstanceInfo']);
        self::assertNotSame($first['instanceId'], $second['instanceId']);
    }

    public function testAFailureArrivesInTheWorkflowWithAllItsDetails(): void
    {
        $registry = new Registry()->workflow('Checkout', static function (WorkflowContext $context) {
            try {
                $context->callActivity('Charge')->await();
            } catch (TaskFailedException $failure) {
                return [
                    $failure->taskName,
                    $failure->getMessage(),
                    $failure->errorType,
                    $failure->stackTrace,
                    $failure->isNonRetriable,
                    $failure->innerFailure?->errorType,
                ];
            }
        });
        $failed = $this->event(-1, 1, 'taskFailed', ['taskScheduledId' => 1, 'failureDetails' => [
            'errorType' => 'CardDeclined',
            'errorMessage' => 'no funds',
            'stackTrace' => ['value' => '#0'],
            'isNonRetriable' => true,
            'innerFailure' => ['errorType' => 'BankError', 'errorMessage' => 'x'],
        ]]);

        $answer = $this->turn($registry, [
            $this->started(),
            $this->event(1, 0, 'taskScheduled', ['name' => 'Charge']),
        ], [$failed]);

        self::assertSame(
            ['Charge', 'CardDeclined: no funds', 'CardDeclined', '#0', true, 'BankError'],
            json_decode($answer['actions'][0]['completeWorkflow']['result']['value'], true),
        );
    }

    /**
     * @param array<string, mixed> $failure
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenWorkflows')]
    public function testAnExceptionFailsTheWorkflowAndDropsTheTurn(callable $workflow, array $failure): void
    {
        $answer = $this->turn(new Registry()->workflow('Checkout', $workflow), [
            $this->started(),
            $this->event(2, 0, 'timerCreated', []),
        ], []);

        self::assertCount(1, $answer['actions']);
        self::assertArrayNotHasKey('customStatus', $answer);
        $completion = $answer['actions'][0]['completeWorkflow'];
        self::assertSame(3, $completion['workflowStatus']);
        self::assertSame($failure, array_intersect_key($completion['failureDetails'], $failure));
    }

    /** @return iterable<string, array{callable, array<string, mixed>}> */
    public static function brokenWorkflows(): iterable
    {
        yield 'thrown exception' => [
            static fn() => throw new RuntimeException("bad \xFF text"),
            ['errorType' => RuntimeException::class, 'errorMessage' => 'bad ? text', 'isNonRetriable' => false],
        ];
        yield 'non-retriable exception' => [
            static fn() => throw new NonRetriableException('bad input'),
            ['errorType' => NonRetriableException::class, 'isNonRetriable' => true],
        ];
        yield 'non-deterministic history mismatch' => [
            static function (WorkflowContext $context) {
                $context->setCustomStatus('lost with the turn');
                $context->callActivity('Reserve');
                $context->callActivity('Charge')->await(); // History has a timer here.
            },
            ['errorType' => NonDeterministicWorkflowException::class],
        ];
        yield 'name that cannot be sent' => [
            static fn(WorkflowContext $context) => $context->callActivity("\xFF")->await(),
            ['errorType' => InvalidArgumentException::class],
        ];
        $itself = new \stdClass();
        $itself->itself = $itself;
        $list = [];
        $list['itself'] = &$list;
        foreach (['object' => $itself, 'array' => $list, 'nesting' => array_reduce(range(1, 600), static fn(int|array $inner): array => [$inner], 1)] as $kind => $payload) {
            yield "payload without an end, {$kind}" => [
                static fn(WorkflowContext $context) => $context->callActivity('Charge', $payload)->await(),
                ['errorType' => JsonException::class],
            ];
        }
        yield 'type that does not exist' => [
            static fn(WorkflowContext $context) => $context->waitForExternalEvent('go', as: 'App\Missing'),
            ['errorType' => InvalidArgumentException::class],
        ];
        yield 'type of a child workflow that does not exist' => [
            static fn(WorkflowContext $context) => $context->callChildWorkflow('Fulfil', as: 'App\Missing'),
            ['errorType' => InvalidArgumentException::class],
        ];
        yield 'status that cannot be sent' => [static function (WorkflowContext $context): void {
            try {
                $context->setCustomStatus(NAN);
            } catch (JsonException) {
                throw new \DomainException('noticed at once');
            }
        }, ['errorType' => \DomainException::class]];
        yield 'non-JSON result' => [static function (WorkflowContext $context): float {
            $context->callActivity('Reserve');
            $context->createTimer(1);
            return NAN;
        }, ['errorType' => JsonException::class]];
    }

    public function testATimerCannotTakeThePlaceOfOneWithAnotherPurpose(): void
    {
        $registry = new Registry()->workflow('Checkout', static fn(WorkflowContext $ctx) => $ctx->waitForExternalEvent('go', 10)->await());
        $answer = $this->turn($registry, [$this->started(), $this->event(1, 0, 'timerCreated', ['createTimer' => []])], []);
        self::assertSame(NonDeterministicWorkflowException::class, $answer['actions'][0]['completeWorkflow']['failureDetails']['errorType']);

        $registry = new Registry()->workflow('Checkout', static fn(WorkflowContext $ctx) => $ctx->createTimer(10)->await());
        foreach (['externalEvent' => ['name' => 'go'], 'activityRetry' => [], 'childWorkflowRetry' => []] as $origin => $details) {
            $answer = $this->turn($registry, [$this->started(), $this->event(1, 0, 'timerCreated', [$origin => $details])], []);
            self::assertSame(NonDeterministicWorkflowException::class, $answer['actions'][0]['completeWorkflow']['failureDetails']['errorType'] ?? null, $origin);
        }
    }

    public function testAnUnknownWorkflowOrActivityFailsByName(): void
    {
        $workflow = $this->turn(new Registry(), [], [$this->started()])['actions'][0]['completeWorkflow'];
        self::assertSame(NotRegisteredException::class, $workflow['failureDetails']['errorType']);
        self::assertStringContainsString("'Checkout'", $workflow['failureDetails']['errorMessage']);

        $activity = $this->activity(new Registry(), ['name' => 'Charge']);
        self::assertStringContainsString("'Charge'", $activity['failureDetails']['errorMessage']);
        self::assertArrayNotHasKey('result', $activity);

        $missing = $this->activity(new Registry()->activity('Charge', 'App\\Missing'), ['name' => 'Charge']);
        self::assertStringContainsString("'App\\Missing' is neither callable nor a class", $missing['failureDetails']['errorMessage']);
    }

    public function testAnActivityGetsItsContextAndItsResultGoesBack(): void
    {
        $registry = new Registry()
            ->activity('Charge', static fn(ActivityContext $context, array $order): array => [
                $order,
                $context->getActivityName(),
                $context->getInstanceId(),
                $context->getTaskId(),
                $context->getTaskExecutionId(),
            ])
            ->activity('Nothing', static function (): void {});

        $answer = $this->activity($registry, [
            'name' => 'Charge',
            'input' => ['value' => '{"id":1}'],
            'taskExecutionId' => 'tx-1',
        ]);
        self::assertSame(['checkout-1', 4, 'token'], [$answer['instanceId'], $answer['taskId'], $answer['completionToken']]);
        self::assertSame('[{"id":1},"Charge","checkout-1",4,"tx-1"]', $answer['result']['value']);

        self::assertArrayNotHasKey('result', $this->activity($registry, ['name' => 'Nothing']));
    }

    public function testACancelledActivityIsNotReported(): void
    {
        $this->expectException(TaskCancelled::class);

        $this->activity(new Registry()->activity('Charge', static fn() => throw new TaskCancelled()), ['name' => 'Charge']);
    }

    public function testEventsThatWereNotConsumedGoOnToTheNextGeneration(): void
    {
        $registry = new Registry()->workflow('Loop', static function (WorkflowContext $context) {
            $seen = $context->waitForExternalEvent('order')->await();
            $context->continueAsNew($seen);
        });
        $raised = fn(string $name, int $second, ?string $json): array => $this->event(-1, $second, 'eventRaised', [
            'name' => $name,
            'input' => $json === null ? null : ['value' => $json],
        ]);
        $events = [$raised('order', 1, '"a"'), $raised('Order', 2, '{"id":"b"}'), $raised('stop', 3, null), $raised('order', 4, '"c"')];

        $answer = $this->turn($registry, [], [$this->started(name: 'Loop'), ...$events]);

        $completed = $answer['actions'][0]['completeWorkflow'];
        self::assertSame('"a"', $completed['result']['value']);
        self::assertSame(
            [['Order', '{"id":"b"}', 2], ['stop', null, 3], ['order', '"c"', 4]],
            array_map(static fn(array $event): array => [
                $event['eventRaised']['name'],
                $event['eventRaised']['input']['value'] ?? null,
                $event['timestamp']['seconds'] % 60,
            ], $completed['carryoverEvents']),
        );
    }

    /**
     * Otherwise the second wait would have neither an event nor a timer and would hang indefinitely.
     */
    public function testAnEventThatAnEarlierWaitWillTakeDoesNotSpareTheNextWaitItsTimer(): void
    {
        $raised = $this->event(-1, 1, 'eventRaised', ['name' => 'approved']);
        $untimed = new Registry()->workflow('Checkout', static fn(WorkflowContext $context) => $context->whenAll([
            $context->waitForExternalEvent('approved'),
            $context->waitForExternalEvent('Approved', 30),
        ])->await());
        $answer = $this->turn($untimed, [], [$this->started(), $raised]);
        self::assertSame([['name' => 'Approved']], array_column(array_column($answer['actions'], 'createTimer'), 'externalEvent'));

        $timed = new Registry()->workflow('Checkout', static function (WorkflowContext $context) {
            $charge = $context->callActivity('Charge');
            $first = $context->waitForExternalEvent('approved', 60);
            $charge->await();
            $context->whenAll([$first, $context->waitForExternalEvent('approved', 60)])->await();
        });
        $answer = $this->turn($timed, [
            $this->started(),
            $this->event(1, 0, 'taskScheduled', ['name' => 'Charge']),
            $this->event(2, 0, 'timerCreated', []),
        ], [$this->event(-1, 1, 'taskCompleted', ['taskScheduledId' => 1]), $raised]);
        self::assertSame([3], array_column($answer['actions'], 'id'));
    }

    public function testATurnLeavesNothingForTheGarbageCollector(): void
    {
        $registry = new Registry()->workflow('Checkout', static fn(WorkflowContext $context) => $context->whenAll([
            $context->callActivity('Charge'),
            $context->callActivity('Pack'),
        ])->await());
        $this->turn($registry, [], [$this->started()]);
        gc_collect_cycles();

        $this->turn($registry, [
            $this->started(),
            $this->event(1, 0, 'taskScheduled', ['name' => 'Charge']),
            $this->event(2, 0, 'taskScheduled', ['name' => 'Pack']),
        ], [$this->event(-1, 1, 'taskCompleted', ['taskScheduledId' => 1, 'result' => ['value' => '"large"']])]);

        self::assertSame(0, gc_collect_cycles(), 'Worker would retain results until cycle collection runs');
    }

    public function testTheOutputIsNewAlsoWhenTheWorkflowEndsDuringAReplay(): void
    {
        $output = new class implements \JsonSerializable {
            public ?WorkflowContext $context = null;

            #[\Override]
            public function jsonSerialize(): array
            {
                return ['isReplaying' => $this->context?->isReplaying()];
            }
        };
        $registry = new Registry()->workflow('W', static function (WorkflowContext $context) use ($output): object {
            $output->context = $context;

            return $output;
        });
        $item = new Codec()->encode('WorkItem', ['workflowRequest' => [
            'instanceId' => 'w1',
            'pastEvents' => [['eventId' => -1, 'executionStarted' => ['name' => 'W']]],
        ]]);

        $answer = new Codec()->decode('WorkflowResponse', (string) new LocalExecutor($registry, new NullLogger())->execute($item)?->message);

        self::assertSame('{"isReplaying":false}', $answer['actions'][0]['completeWorkflow']['result']['value']);
    }

    public function testASuspendedWorkflowEndsOnlyAfterItsResume(): void
    {
        $registry = new Registry()
            ->workflow('Loop', static fn(WorkflowContext $context) => $context->continueAsNew(2))
            ->workflow('Broken', static fn(): never => throw new DomainException('no'));
        $endings = [];
        foreach (['Loop', 'Broken'] as $name) {
            $suspended = [$this->started(name: $name), $this->event(-1, 1, 'executionSuspended', [])];
            self::assertSame([], $this->turn($registry, [], $suspended)['actions'] ?? [], $name);
            $resumed = $this->turn($registry, $suspended, [$this->event(-1, 2, 'executionResumed', [])]);
            $endings[$name] = $resumed['actions'][0]['completeWorkflow'];
        }

        self::assertSame('2', $endings['Loop']['result']['value']);
        self::assertSame(DomainException::class, $endings['Broken']['failureDetails']['errorType']);
    }

    public function testEveryUseOfAClassGetsANewObject(): void
    {
        $registry = new Registry()->activity('Count', CountingActivity::class)->activity('Broken', stdClass::class);

        self::assertSame('1', $this->activity($registry, ['name' => 'Count'])['result']['value']);
        self::assertSame('1', $this->activity($registry, ['name' => 'Count'])['result']['value']);
        self::assertStringContainsString(
            '__invoke()',
            $this->activity($registry, ['name' => 'Broken'])['failureDetails']['errorMessage'],
        );
    }

    public function testDatesAreSentInTheFormatThatTheyAreReadIn(): void
    {
        $order = new \stdClass();
        $order->placed = new \DateTimeImmutable('2026-01-02T03:04:05Z');
        $order->lines = [['sku' => 'a', 'within' => new \DateInterval('PT90S')]];
        $registry = new Registry()->workflow('Checkout', static fn(WorkflowContext $context) => $context->callActivity('Charge', ['order' => $order])->await());

        $input = $this->turn($registry, [], [$this->started()])['actions'][0]['scheduleTask']['input']['value'];

        ['order' => $sent] = json_decode($input, true);
        self::assertStringStartsWith('2026-01-02T03:04:05', $sent['placed']);
        self::assertSame(90, $this->seconds($sent['lines'][0]['within']));
        self::assertSame('a', $sent['lines'][0]['sku']);
    }

    private function seconds(string $duration): int
    {
        return new \DateTimeImmutable('@0')->add(new \DateInterval($duration))->getTimestamp();
    }

    public function testAnIndependentWorkflowMayRunInAnotherApp(): void
    {
        $registry = new Registry()->workflow('Checkout', static fn(WorkflowContext $context) => $context->scheduleNewWorkflow('Audit', [7], appId: 'books'));

        [$start] = $this->turn($registry, [], [$this->started()])['actions'];

        self::assertSame('books', $start['router']['targetAppID']);
        self::assertSame(['Audit', '[7]'], [$start['createDetachedWorkflow']['name'], $start['createDetachedWorkflow']['input']['value']]);
    }

    public function testAnIndependentWorkflowKeepsTheIdThatHistoryRecorded(): void
    {
        $registry = new Registry()->workflow('Checkout', static fn(WorkflowContext $context) => $context->scheduleNewWorkflow('Audit'));

        // A rerun has another instance ID, so it would derive another one.
        $answer = $this->turn($registry, [
            $this->started(),
            $this->event(1, 0, 'detachedWorkflowInstanceCreated', ['instanceId' => 'independent-7']),
        ], []);

        self::assertCount(1, $answer['actions'], 'It must not start twice.');
        self::assertSame('"independent-7"', $answer['actions'][0]['completeWorkflow']['result']['value']);
    }

    /**
     * After continue-as-new, Dapr runs the first turn with another execution ID than all later ones.
     */
    public function testAGenerationKeepsItsIdsWhenDaprChangesTheExecutionId(): void
    {
        $registry = new Registry()->workflow('Checkout', static function (WorkflowContext $context): void {
            $key = $context->getRandomId('payment');
            $context->callChildWorkflow('Pay', $key, retryPolicy: new RetryPolicy(3, 1))->await();
        });

        $child = $this->turn($registry, [], [$this->started()], 'first-turn')['actions'][0]['createChildWorkflow'];
        $past = [$this->started(), $this->event(1, 0, 'childWorkflowInstanceCreated', ['name' => 'Pay'])];
        $failed = $this->failed('childWorkflowInstanceFailed', 1, 1);
        $timer = $this->turn($registry, $past, [$failed], 'later-turn')['actions'][0]['createTimer'];
        $retry = $this->turn(
            $registry,
            [...$past, $failed, $this->event(2, 1, 'timerCreated', ['childWorkflowRetry' => []])],
            [$this->event(-1, 2, 'timerFired', ['timerId' => 2])],
            'later-turn',
        )['actions'][0]['createChildWorkflow'];
        self::assertSame($child['input'], $retry['input']);
        self::assertSame($child['instanceId'], $timer['childWorkflowRetry']['instanceId']);
        self::assertSame($child['instanceId'], $retry['retryParentInstanceInfo']['instanceID']);

        $next = $this->turn($registry, [], [['timestamp' => ['seconds' => self::START, 'nanos' => 5000]] + $this->started()], 'first-turn');
        self::assertNotSame($child['input'], $next['actions'][0]['createChildWorkflow']['input']);
        self::assertNotSame($child['instanceId'], $next['actions'][0]['createChildWorkflow']['instanceId']);
    }

    /**
     * @param list<array<string, mixed>> $past
     * @param list<array<string, mixed>> $new
     *
     * @return array<string, mixed>
     */
    private function turn(Registry $registry, array $past, array $new, string $execution = 'exec-1'): array
    {
        return $this->execute($registry, WorkItemKind::Workflow, ['workflowRequest' => [
            'instanceId' => 'checkout-1',
            'executionId' => ['value' => $execution],
            'pastEvents' => $past,
            'newEvents' => $new,
        ]]);
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     */
    private function activity(Registry $registry, array $request): array
    {
        return $this->execute($registry, WorkItemKind::Activity, ['activityRequest' => [
            'taskId' => 4,
            'workflowInstance' => ['instanceId' => 'checkout-1'],
            ...$request,
        ]]);
    }

    private function execute(Registry $registry, WorkItemKind $kind, array $item): array
    {
        $codec = new Codec();
        $bytes = $codec->encode('WorkItem', ['completionToken' => 'token', ...$item]);
        $result = new LocalExecutor($registry, new NullLogger())->execute($bytes);
        self::assertSame($kind, $result?->kind);

        return $codec->decode($kind->message(), $result->message);
    }

    /** @return array<string, mixed> */
    private function started(?string $input = null, string $name = 'Checkout'): array
    {
        return $this->event(-1, 0, 'executionStarted', [
            'name' => $name,
            'input' => $input === null ? null : ['value' => $input],
        ]);
    }

    /** @return array<string, mixed> */
    private function failed(string $type, int $taskId, int $second): array
    {
        return $this->event(-1, $second, $type, [
            'taskScheduledId' => $taskId,
            'failureDetails' => ['errorType' => 'Boom', 'errorMessage' => 'failed'],
        ]);
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed>
     */
    private function event(int $id, int $second, string $type, array $content, int $nanos = 0): array
    {
        return [
            'eventId' => $id,
            'timestamp' => ['seconds' => self::START + $second, 'nanos' => $nanos],
            $type => $content,
        ];
    }
}

final class CountingActivity
{
    private int $uses = 0;

    public function __invoke(): int
    {
        return ++$this->uses;
    }
}
