<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\MockTransport;
use Dapr\Tests\Mocks\WebServer;
use Dapr\Worker\Internal\AppTransport;
use Dapr\Workflow\Internal\Worker\DispatchFailure;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemKind;
use Dapr\Workflow\Internal\Worker\WorkItemResult;
use Dapr\Workflow\Internal\Worker\WorkItemSignature;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Throwable;

final class DispatchingWorkerTest extends WorkflowWorkerTestCase
{
    /** PCOV would only slow down the endless workflow. The limit shows that its loop does not fill the memory. */
    private const array SETTINGS = ['-d', 'pcov.enabled=0', '-d', 'memory_limit=64M', '-d', 'log_errors=1', '-d', 'error_log='];

    public function testReusingTheBuilderDoesNotChangeAnExistingHandlersSecret(): void
    {
        $builder = new DaprAppBuilder();
        $first = $builder->workflows(new Registry()->activity('Count', static fn() => 1), 'one')->build();
        $second = $builder->workflows(new Registry()->activity('Count', static fn() => 2), 'two')->build();
        $item = self::activity('Count', 1);
        self::assertSame(401, $first->handle(self::signed($item, 'two'))->getStatusCode());
        self::assertSame(200, $first->handle(self::signed($item, 'one'))->getStatusCode());
        self::assertSame(200, $second->handle(self::signed($item, 'two'))->getStatusCode());
    }

    public function testTheWorkflowRouteRemainsAvailableToAppsWithoutWorkflows(): void
    {
        $app = new DaprAppBuilder()->invocation('dapr/workflow/work-item', static fn() => 1)->build();
        self::assertContains(HttpExecutor::PATH, array_column($app->routes(), 'path'));
        $this->expectException(InvalidArgumentException::class);
        new DaprAppBuilder()->workflows(new Registry())->invocation('dapr/workflow/work-item', static fn() => 1)->build();
    }

    public function testTheAppRunsTheWorkItemsItIsHanded(): void
    {
        $registry = new Registry()->activity('Double', static fn($_, int $number): int => $number * 2);
        $handler = new DaprAppBuilder()->workflows($registry, 'secret')->build();

        $done = $handler->handle(self::signed(self::activity('Double', 3, '21')));
        self::assertSame(200, $done->getStatusCode());
        self::assertSame(WorkItemKind::Activity->value, $done->getHeaderLine(HttpExecutor::KIND_HEADER));
        self::assertSame('42', new Codec()->decode('ActivityResponse', (string) $done->getBody())['result']['value']);

        $ping = new Codec()->encode('WorkItem', ['healthPing' => []]);
        self::assertSame(204, $handler->handle(self::signed($ping))->getStatusCode());
        self::assertSame(400, $handler->handle(self::signed('x'))->getStatusCode());
        self::assertSame(404, new DaprAppBuilder()->build()->handle(new ServerRequest('POST', HttpExecutor::PATH))->getStatusCode());

        $this->expectException(IllegalStateTransition::class);
        $registry->activity('Late', static fn(): null => null);
    }

    /**
     * The web server runs each turn in a request of its own. That must not change what Dapr is told, also not when the
     * turn ends inside a `finally` block or fails.
     */
    public function testTurnsHaveTheSameAnswersInTheWebServerAsInTheWorker(): void
    {
        $event = static fn(int $id, string $type, array $data): array => ['eventId' => $id, 'timestamp' => ['seconds' => 1_767_225_600 + abs($id)], $type => $data];
        $started = static fn(string $name): array => $event(-1, 'executionStarted', ['name' => $name, 'input' => ['value' => '7']]);
        $charged = [
            $started('Order'),
            $event(1, 'taskScheduled', ['name' => 'Charge']),
            $event(-1, 'taskCompleted', ['taskScheduledId' => 1, 'result' => ['value' => '"receipt"']]),
        ];
        $unlocked = [
            ...$charged,
            $event(2, 'timerCreated', []),
            $event(-1, 'timerFired', ['timerId' => 2]),
            $event(3, 'taskScheduled', ['name' => 'Unlock']),
            $event(-1, 'taskCompleted', ['taskScheduledId' => 3]),
        ];
        $turns = [
            'waits for the activity' => ['scheduleTask', [], [$started('Order')]],
            'waits for the timer' => ['createTimer', array_slice($charged, 0, 2), [$charged[2]]],
            'waits in the finally block' => ['scheduleTask', array_slice($unlocked, 0, 4), [$unlocked[4]]],
            'ends' => ['completeWorkflow', array_slice($unlocked, 0, 6), [$unlocked[6]]],
            'fails, because it waits in another fiber' => ['completeWorkflow', [], [$started('WrongWait')]],
        ];
        $inWorker = new LocalExecutor(require __DIR__ . '/../Fixtures/workflow-registry.php', new NullLogger());

        $this->withApp(static function (SidecarTransport $app) use ($turns, $inWorker): void {
            $inWebServer = new HttpExecutor($app, 'secret', new NullLogger());
            foreach ($turns as $title => [$action, $past, $new]) {
                $item = self::turn($past, $new);
                $answer = self::response($inWebServer->execute($item, static fn(): bool => true));

                self::assertSame([$action], array_map(static fn(array $asked): string => array_keys($asked)[1], $answer['actions']), $title);
                self::assertSame(self::response($inWorker->execute($item)), $answer, $title);
            }
        });
    }

    /**
     * PHP cannot stop a loop that catches everything, so the process ends and says why. For a dispatching worker that is only
     * the request, and the worker goes on.
     */
    public function testAnEndlessWorkflowEndsItsProcessWithAnExplanation(): void
    {
        // Both loops need a second of CPU time, so they run at once.
        $worker = proc_open(
            [PHP_BINARY, ...self::SETTINGS, __DIR__ . '/../Fixtures/endless-workflow.php'],
            [['null'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($worker);
        $log = $this->withApp(function (SidecarTransport $app): void {
            $executor = new HttpExecutor($app, 'secret', new NullLogger(), firstDelay: 0.001);
            $started = ['eventId' => -1, 'executionStarted' => ['name' => 'Endless']];
            try {
                // Not wanted any more after the first attempt; "testTheAppIsAskedAgainUntilItAnswers" has the others.
                $executor->execute(self::turn([], [$started]), static fn(): bool => false);
                self::fail('The app cannot answer.');
            } catch (DaprException $failure) {
                self::assertSame(500, $failure->getStatusCode());
            }

            $this->loop = $this->loop($executor, [$this->sidecar([self::activity('Where', 1)], stopAfter: 1)]);
            $this->loop->run();
        });

        self::assertSame('"cli-server"', $this->reported[0]['result']['value']);
        $explanation = 'Workflow order-1 waits in an endless loop';
        self::assertStringContainsString($explanation, $log);

        self::assertSame('', stream_get_contents($pipes[1]), 'nothing else runs in the worker');
        self::assertStringContainsString($explanation, (string) stream_get_contents($pipes[2]));
        self::assertSame(1, proc_close($worker));
    }

    /**
     * The sidecar adds the app token to every call it forwards, so the token alone proves nothing.
     */
    public function testWorkThatOurWorkerDidNotSignIsRefused(): void
    {
        $ran = false;
        $registry = new Registry()->activity('Charge', static function () use (&$ran): void {
            $ran = true;
        });
        $item = self::activity('Charge', 1);
        $forwarded = new ServerRequest('POST', HttpExecutor::PATH, ['dapr-api-token' => 'secret'], $item);
        $tampered = self::signed($item)->withBody(Utils::streamFor(self::activity('Charge', 2)));

        foreach ([$forwarded, $tampered, self::signed($item, 'guessed')] as $request) {
            $handler = new DaprAppBuilder()->workflows($registry, 'secret')->build();
            self::assertSame(401, $handler->handle($request)->getStatusCode());
        }
        // Without a secret, requests cannot be authenticated and are rejected.
        $open = new DaprAppBuilder()->workflows($registry)->build();
        self::assertSame(401, $open->handle(self::signed($item, ''))->getStatusCode());
        self::assertFalse($ran);

        foreach ([null, ''] as $missing) {
            try {
                WorkflowWorker::dispatchingTo('http://127.0.0.1:1', secret: $missing);
                self::fail('A worker without a secret cannot sign.');
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString('APP_API_TOKEN', $refused->getMessage());
            }
        }
    }

    public function testAnExplicitSecretWinsOverTheTokenOfTheApp(): void
    {
        putenv('APP_API_TOKEN=for everything else');
        $app = new DaprAppBuilder()->workflows(new Registry()->activity('Count', static fn() => 1), 'for workflows')->build();
        $status = static fn(string $secret): int => $app->handle(
            self::signed(self::activity('Count', 1), $secret)->withHeader('dapr-api-token', 'for everything else'),
        )->getStatusCode();

        self::assertSame([200, 401], [$status('for workflows'), $status('for everything else')]);
        putenv('APP_API_TOKEN');
        self::assertInstanceOf(WorkflowWorker::class, WorkflowWorker::dispatchingTo('http://127.0.0.1:1', secret: 'for workflows'));
    }

    public function testAnAppThatIsDownIsNotFlooded(): void
    {
        $executor = new HttpExecutor(new MockTransport(array_fill(0, 5, new Response(503))), 'secret', new NullLogger(), firstDelay: 0.02);
        $began = hrtime(true);
        try {
            $executor->execute(self::activity('Charge', 1), static fn(): bool => true);
            self::fail('The app never answers');
        } catch (DispatchFailure) {
        }

        self::assertGreaterThanOrEqual(0.29, (hrtime(true) - $began) / 1e9, 'Each pause is twice as long as the one before');
    }

    /** Dapr would otherwise send the same item again, as often as the retry policy allows. */
    public function testAnItemThatIsTooLargeIsNotRetried(): void
    {
        $result = self::dispatcher(new MockTransport([new Response(413)]))->execute(self::activity('Charge', 1), static fn(): bool => true);

        self::assertTrue(new Codec()->decode('ActivityResponse', (string) $result?->message)['failureDetails']['isNonRetriable']);
    }

    /**
     * @param list<Response|Throwable> $answers
     * @param string|null $outcome the error type of the reported failure, or null when the item stays unanswered
     */
    #[DataProvider('appAnswers')]
    public function testTheAppIsAskedAgainUntilItAnswers(array $answers, string $item, bool $wanted, ?string $outcome): void
    {
        $mock = new MockTransport($answers);
        try {
            $result = self::dispatcher($mock)->execute($item, static fn(): bool => $wanted);
            self::assertNotNull($result);
            $message = new Codec()->decode($result->kind->message(), $result->message);
            self::assertSame([$outcome, 1, 'token-1'], [
                $message['failureDetails']['errorType'] ?? 'result',
                $message['taskId'],
                $message['completionToken'],
            ]);
        } catch (DaprException) {
            self::assertNull($outcome, 'The sidecar must get an answer');
        }
        self::assertCount(0, $mock);
    }

    /** @return iterable<string, array{list<Response|Throwable>, string, bool, string|null}> */
    public static function appAnswers(): iterable
    {
        $crash = new Response(500);
        $done = self::activityAnswer();
        $activity = self::activity('Charge', 1);

        yield 'app not started yet' => [[new ConnectionFailed('refused'), $done], $activity, true, 'result'];
        yield 'answer for another activity' => [[self::activityAnswer(2), $done], $activity, true, 'result'];
        yield 'answer of another kind' => [[$done->withHeader(HttpExecutor::KIND_HEADER, 'workflow'), $done], $activity, true, 'result'];
        yield 'malformed answer' => [[$done->withBody(Utils::streamFor("\x80")), $done], $activity, true, 'result'];
        yield 'page of the app' => [[new Response(200), $done], $activity, true, 'result'];
        yield 'item too large for the app' => [[new Response(413)], $activity, true, 'RequestTooLarge'];
        yield 'activity that always crashes' => [array_fill(0, 5, $crash), $activity, true, 'AppCrashed'];
        yield 'app and worker stop' => [[new Response(503)], $activity, false, null];
        yield 'workflow that always crashes' => [array_fill(0, 5, $crash), self::turn([], []), true, null];
    }

    #[TestWith([401, 1, true])]
    #[TestWith([404, 1, true])]
    #[TestWith([204, 5, true])]
    #[TestWith([429, 5, false])]
    #[TestWith([503, 5, false])]
    public function testDispatchFailuresReleaseTheWorkerSlot(int $status, int $attempts, bool $permanent): void
    {
        $mock = new MockTransport(array_fill(0, $attempts, new Response($status)));
        try {
            self::dispatcher($mock)->execute(self::activity('Charge', 1), static fn(): bool => true);
            self::fail('The item cannot be completed');
        } catch (DispatchFailure $failure) {
            self::assertSame($permanent, $failure->permanent);
        }
        self::assertCount(0, $mock);
    }

    /**
     * @param Closure(SidecarTransport): void $test reaches the app on PHP's web server
     *
     * @return string what the web server has logged
     */
    private function withApp(Closure $test): string
    {
        $server = WebServer::start(__DIR__ . '/../Fixtures/workflow-app.php', ['APP_API_TOKEN' => 'secret'], self::SETTINGS);
        putenv('APP_API_TOKEN=secret');
        try {
            $test(AppTransport::to("{$server->url}/", 10.0));
        } finally {
            $log = $server->stop();
        }

        return $log;
    }

    /**
     * @param list<array<string, mixed>> $past
     * @param list<array<string, mixed>> $new
     */
    private static function turn(array $past, array $new): string
    {
        return new Codec()->encode('WorkItem', [
            'workflowRequest' => ['instanceId' => 'order-1', 'pastEvents' => $past, 'newEvents' => $new],
            'completionToken' => 'token',
        ]);
    }

    /**
     * @return array<string, mixed> without the stack trace of a failure, which names the web server
     */
    private static function response(?WorkItemResult $result): array
    {
        $answer = new Codec()->decode('WorkflowResponse', (string) $result?->message);
        unset($answer['actions'][0]['completeWorkflow']['failureDetails']['stackTrace']);

        return $answer;
    }

    private static function activityAnswer(int $id = 1): Response
    {
        return new Response(200, [HttpExecutor::KIND_HEADER => 'activity'],
            new Codec()->encode('ActivityResponse', ['taskId' => $id, 'completionToken' => "token-{$id}"]));
    }

    private static function dispatcher(MockTransport $app): HttpExecutor
    {
        return new HttpExecutor($app, 'secret', new NullLogger(), firstDelay: 0.001);
    }

    private static function signed(string $workItem, string $secret = 'secret'): ServerRequest
    {
        return new ServerRequest('POST', HttpExecutor::PATH, [
            WorkItemSignature::HEADER => WorkItemSignature::of($workItem, $secret),
        ], $workItem);
    }
}
