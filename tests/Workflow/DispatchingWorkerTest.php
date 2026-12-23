<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemKind;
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
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        // The app has just started, so initial connection attempts fail and are retried.
        $app = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/../Fixtures/workflow-app.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: ['APP_API_TOKEN' => 'secret'] + getenv(),
        );
        self::assertIsResource($app);
        putenv('APP_API_TOKEN=secret');
        try {
            $this->loop = $this->loop(
                new HttpExecutor("http://{$address}/", 'secret', 10.0, new NullLogger()),
                [$this->sidecar([self::activity('Where', 1)], stopAfter: 1)],
            );
            $this->loop->run();
        } finally {
            proc_terminate($app);
            proc_close($app);
        }

        self::assertSame('"cli-server"', $this->reported[0]['result']['value']);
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
        $mock = new \GuzzleHttp\Handler\MockHandler($answers);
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
        $mock = new \GuzzleHttp\Handler\MockHandler(array_fill(0, $attempts, new \GuzzleHttp\Psr7\Response($status)));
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
        $executor = self::dispatcher(new \GuzzleHttp\Handler\MockHandler());
        self::assertNull($executor->execute(new Codec()->encode('WorkItem', ['healthPing' => []]), static fn() => true));
    }

    public function testAnActivityThatKeepsCrashingTheAppFails(): void
    {
        $executor = self::dispatcher(new \GuzzleHttp\Handler\MockHandler(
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
        $mock = new \GuzzleHttp\Handler\MockHandler([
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
        $mock = new \GuzzleHttp\Handler\MockHandler([self::activityAnswer()]);
        $item = self::activity('Charge', 1);

        self::dispatcher($mock)->execute($item, static fn(): bool => true);

        $request = $mock->getLastRequest();
        self::assertSame('app-token', $request?->getHeaderLine('dapr-api-token'));
        self::assertSame(WorkItemSignature::of($item, 'secret'), $request->getHeaderLine(WorkItemSignature::HEADER));

        $this->expectException(InvalidArgumentException::class);
        WorkflowWorker::dispatchingTo('http://127.0.0.1:1', secret: '');
    }

    private static function activityAnswer(int $id = 1): \GuzzleHttp\Psr7\Response
    {
        return new \GuzzleHttp\Psr7\Response(200, [HttpExecutor::KIND_HEADER => 'activity'],
            new Codec()->encode('ActivityResponse', ['taskId' => $id, 'completionToken' => "token-{$id}"]));
    }

    private static function dispatcher(\GuzzleHttp\Handler\MockHandler $app): HttpExecutor
    {
        $executor = new HttpExecutor('http://app', 'secret', 1.0, new NullLogger(), firstDelay: 0.001);
        $transport = new ReflectionProperty($executor, 'app')->getValue($executor);
        $client = new ReflectionProperty($transport, 'client')->getValue($transport);
        $client->getConfig('handler')->setHandler($app);

        return $executor;
    }

    private static function signed(string $workItem, string $secret = 'secret'): ServerRequest
    {
        return new ServerRequest('POST', HttpExecutor::PATH, [
            WorkItemSignature::HEADER => WorkItemSignature::of($workItem, $secret),
        ], $workItem);
    }
}
