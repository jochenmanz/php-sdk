<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Tests\Mocks\MockTransport;
use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Codec;
use Dapr\Worker\Internal\AppTransport;
use Dapr\Workflow\Internal\Worker\DispatchFailure;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemKind;
use Dapr\Workflow\Internal\Worker\WorkItemResult;
use Dapr\Workflow\Internal\Worker\WorkItemSignature;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use Psr\Log\NullLogger;
use ReflectionProperty;

final class DispatchingWorkerTest extends WorkflowWorkerTestCase
{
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

    public function testADispatchingWorkerHandsTheWorkToTheApp(): void
    {
        $this->withApp(function (SidecarTransport $app): void {
            $this->loop = $this->loop(
                new HttpExecutor($app, 'secret', new NullLogger()),
                [$this->sidecar([self::activity('Where', 1)], stopAfter: 1)],
            );
            $this->loop->run();
        });

        self::assertSame('"cli-server"', $this->reported[0]['result']['value']);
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
     * The process that ends is only the request here, so the worker and the other work items go on.
     */
    public function testAnEndlessWorkflowEndsItsRequestAndNotTheWorker(): void
    {
        $this->withApp(static function (SidecarTransport $app): void {
            $executor = new HttpExecutor($app, 'secret', new NullLogger(), firstDelay: 0.001);
            $started = ['eventId' => -1, 'executionStarted' => ['name' => 'Endless']];
            // The first item waits until the app has started.
            self::assertNotNull(new HttpExecutor($app, 'secret', new NullLogger())->execute(self::activity('Where', 1), static fn(): bool => true));
            try {
                $executor->execute(self::turn([], [$started]), static fn(): bool => true);
                self::fail('The app cannot answer.');
            } catch (DispatchFailure $failure) {
                self::assertSame([500, false], [$failure->getStatusCode(), $failure->permanent]);
            }
            self::assertNotNull($executor->execute(self::activity('Where', 2), static fn(): bool => true));
        });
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
        $tampered = self::signed($item)->withBody(\GuzzleHttp\Psr7\Utils::streamFor(self::activity('Charge', 2)));

        foreach ([$forwarded, $tampered, self::signed($item, 'guessed')] as $request) {
            $handler = new DaprAppBuilder()->workflows($registry, 'secret')->build();
            self::assertSame(401, $handler->handle($request)->getStatusCode());
        }
        // Without a secret, requests cannot be authenticated and are rejected.
        $open = new DaprAppBuilder()->workflows($registry)->build();
        self::assertSame(401, $open->handle(self::signed($item, ''))->getStatusCode());
        self::assertFalse($ran);

        $this->expectException(InvalidArgumentException::class);
        WorkflowWorker::dispatchingTo('http://127.0.0.1:1');
    }

    /**
     * @param list<\GuzzleHttp\Psr7\Response|Throwable> $answers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('appAnswers')]
    public function testTheAppIsAskedAgainUntilItAnswers(array $answers, string $item, bool $wanted, ?string $outcome): void
    {
        $mock = new MockTransport($answers);
        $executor = self::dispatcher($mock);

        try {
            $result = $executor->execute($item, static fn(): bool => $wanted && $mock->count() > 0);
            self::assertNotNull($result);
            $message = new Codec()->decode($result->kind->message(), $result->message);
            self::assertSame($outcome, $message['failureDetails']['errorType'] ?? 'result');
        } catch (DaprException) {
            self::assertNull($outcome, 'Item should remain unanswered');
        }
        self::assertCount(0, $mock);
    }

    /** @return iterable<string, array{list<mixed>, string, bool, string|null}> */
    public static function appAnswers(): iterable
    {
        $crash = new \GuzzleHttp\Psr7\Response(500);
        $done = self::activityAnswer();
        $activity = self::activity('Charge', 1);
        $turn = new Codec()->encode('WorkItem', ['workflowRequest' => ['instanceId' => 'a']]);

        yield 'mismatched activity' => [[self::activityAnswer(2), $done], $activity, true, 'result'];
        yield 'mismatched kind' => [[$done->withHeader(HttpExecutor::KIND_HEADER, 'workflow'), $done], $activity, true, 'result'];
        yield 'missing result' => [[new \GuzzleHttp\Psr7\Response(204), $done], $activity, true, 'result'];
        yield 'malformed result' => [[$done->withBody(\GuzzleHttp\Psr7\Utils::streamFor("\x80")), $done], $activity, true, 'result'];
        yield 'too large' => [[new \GuzzleHttp\Psr7\Response(413)], $activity, true, 'RequestTooLarge'];
        yield 'non-workflow response' => [[new \GuzzleHttp\Psr7\Response(200), $done], $activity, true, 'result'];
        yield 'app stopping with worker' => [[new \GuzzleHttp\Psr7\Response(503)], $activity, false, null];
        yield 'workflow turn crashing app' => [[$crash], $turn, false, null];
    }

    #[\PHPUnit\Framework\Attributes\TestWith([401, 1, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([403, 1, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([404, 1, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([204, 5, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([503, 5, false])]
    public function testDispatchFailuresReleaseTheWorkerSlot(int $status, int $attempts, bool $permanent): void
    {
        $mock = new MockTransport(array_fill(0, $attempts, new \GuzzleHttp\Psr7\Response($status)));
        try {
            self::dispatcher($mock)->execute(self::activity('Charge', 1), static fn() => true);
            self::fail('The item cannot be completed');
        } catch (\Dapr\Workflow\Internal\Worker\DispatchFailure $failure) {
            self::assertSame($permanent, $failure->permanent);
        }
        self::assertCount(0, $mock);
    }

    public function testAHealthPingNeverReachesTheApp(): void
    {
        $executor = self::dispatcher(new MockTransport());
        self::assertNull($executor->execute(new Codec()->encode('WorkItem', ['healthPing' => []]), static fn() => true));
    }

    public function testAnActivityThatKeepsCrashingTheAppFails(): void
    {
        $executor = self::dispatcher(new MockTransport(
            array_fill(0, 5, new \GuzzleHttp\Psr7\Response(500)),
        ));
        $result = $executor->execute(self::activity('Charge', 9), static fn(): bool => true);

        $answer = new Codec()->decode('ActivityResponse', (string) $result?->message);
        self::assertSame([9, 'token-9', 'AppCrashed'], [
            $answer['taskId'],
            $answer['completionToken'],
            $answer['failureDetails']['errorType'],
        ]);
    }

    public function testAStopDuringThePauseEndsTheAttempts(): void
    {
        $mock = new MockTransport([
            new \GuzzleHttp\Psr7\Response(503),
            new \GuzzleHttp\Psr7\Response(200, [HttpExecutor::KIND_HEADER => 'activity']),
        ]);
        $asked = 0;
        try {
            self::dispatcher($mock)->execute(self::activity('Charge', 1), static function () use (&$asked): bool {
                return ++$asked === 1;
            });
            self::fail('Item must remain unanswered');
        } catch (DaprException $failure) {
            self::assertSame(503, $failure->getStatusCode());
        }
        self::assertCount(1, $mock);
    }

    public function testTheAppTokenIsSentBesideASeparateSecret(): void
    {
        putenv('APP_API_TOKEN=app-token');
        $transport = AppTransport::to('http://app', 1.0);
        self::assertSame('app-token', new ReflectionProperty($transport, 'sidecar')->getValue($transport)->apiToken);

        $mock = new MockTransport([self::activityAnswer()]);
        $item = self::activity('Charge', 1);

        self::dispatcher($mock)->execute($item, static fn(): bool => true);

        $request = $mock->lastRequest();
        self::assertSame(WorkItemSignature::of($item, 'secret'), $request?->getHeaderLine(WorkItemSignature::HEADER));

        $this->expectException(InvalidArgumentException::class);
        WorkflowWorker::dispatchingTo('http://127.0.0.1:1', secret: '');
    }

    /**
     * @param Closure(SidecarTransport): void $test reaches the app on PHP's web server
     */
    private function withApp(Closure $test): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        // The app has just started, so initial connection attempts fail and are retried.
        $app = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/../Fixtures/workflow-app.php'],
            [['null'], ['null'], ['null']],
            $pipes,
            env_vars: ['APP_API_TOKEN' => 'secret'] + getenv(),
        );
        self::assertIsResource($app);
        putenv('APP_API_TOKEN=secret');
        try {
            $test(AppTransport::to("http://{$address}/", 10.0));
        } finally {
            proc_terminate($app);
            proc_close($app);
        }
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

    private static function activityAnswer(int $id = 1): \GuzzleHttp\Psr7\Response
    {
        return new \GuzzleHttp\Psr7\Response(200, [HttpExecutor::KIND_HEADER => 'activity'],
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
