<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\ReentrantConfig;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Tests\Mocks\ScheduleExplorer;
use Fiber;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/** Waits while it is read: when the state is loaded, and when a failed nested call is rolled back. */
final class SlowText
{
    public static bool $isReadable = true;

    public function __construct(
        public string $text,
    ) {}

    /** @param array{text: string} $data */
    public static function fromArray(array $data): self
    {
        ScheduleExplorer::pause();

        return self::$isReadable ? new self($data['text']) : throw new RuntimeException('cannot be read');
    }
}

final class ScheduledState
{
    public ?SlowText $a = null;
    public ?SlowText $b = null;
    public ?SlowText $nested = null;
    public ?SlowText $goodbye = null;
}

#[ActorInterface]
interface ScheduledActorApi
{
    public function write(string $key): void;

    public function writeAfterAFailedNestedCall(string $key): void;

    public function writeAndCallOthers(string $key): void;

    public function writeAndFail(string $key): void;

    public function writeAndSave(string $key): void;

    public function save(string $key): void;

    public function saveAndFail(string $key): void;

    public function read(): ScheduledState;
}

final class ScheduledActor extends Actor implements ScheduledActorApi
{
    public static int $running = 0;
    public static int $mostRunning = 0;
    public static int $mostDeactivations = 0;
    public static ?Closure $callItself = null;
    /** @var list<Closure(): mixed> calls to other actors */
    public static array $others = [];
    public static bool $failsToDeactivate = false;

    private int $deactivations = 0;

    #[\Override]
    public function onActivation(): void
    {
        ScheduleExplorer::pause();
    }

    #[\Override]
    public function onDeactivation(): void
    {
        self::$mostDeactivations = max(self::$mostDeactivations, ++$this->deactivations);
        $this->state(ScheduledState::class)->goodbye = new SlowText('saved');
        ScheduleExplorer::pause();
        if (self::$failsToDeactivate) {
            throw new RuntimeException('fails after it has written');
        }
    }

    #[\Override]
    public function write(string $key): void
    {
        self::$mostRunning = max(self::$mostRunning, ++self::$running);
        try {
            $this->state(ScheduledState::class)->{$key} = new SlowText('saved');
            ScheduleExplorer::pause();
        } finally {
            self::$running--;
        }
    }

    #[\Override]
    public function writeAfterAFailedNestedCall(string $key): void
    {
        $this->state(ScheduledState::class)->{$key} = new SlowText('rolled back');
        (self::$callItself)();
        $this->write($key);
    }

    /** Calls them at the same time, and catches every failure. */
    #[\Override]
    public function writeAndCallOthers(string $key): void
    {
        $this->state(ScheduledState::class)->{$key} = new SlowText('rolled back');
        Concurrent::all(...array_map(static fn(Closure $call): Closure => static function () use ($call): void {
            try {
                $call();
            } catch (DaprException) {
            }
        }, self::$others));
        $this->write($key);
    }

    #[\Override]
    public function writeAndFail(string $key): void
    {
        $this->write($key);

        throw new RuntimeException('fails after it has written');
    }

    #[\Override]
    public function writeAndSave(string $key): void
    {
        $this->write($key);
        $this->saveState();
    }

    #[\Override]
    public function save(string $key): void
    {
        $this->state(ScheduledState::class)->{$key} = new SlowText('saved');
        $this->saveState();
    }

    #[\Override]
    public function saveAndFail(string $key): void
    {
        $this->save($key);
        $this->state(ScheduledState::class)->nested = new SlowText('must not be saved');

        throw new RuntimeException('fails after it has written');
    }

    #[\Override]
    public function read(): ScheduledState
    {
        return $this->state(ScheduledState::class);
    }
}

/**
 * Callbacks for one actor that arrive while others wait, in every order. The sidecar usually holds them back, but not after
 * it has given up on a call that still runs here.
 */
final class TurnScheduleTest extends TestCase implements SidecarTransport
{
    /** @var array<string, mixed> what the state store has */
    private array $store = [];

    private bool $refusesNextSave = false;

    private DaprAppHandler $app;

    private DaprClient $client;

    /** A nested call that goes on after the call that led to it has failed. */
    private ?Fiber $unfinished = null;

    /**
     * Each call writes the property that it is named after.
     *
     * @return iterable<string, array{calls: array<string, array{0: string, 1?: string}>, statuses: list<int>, keepActive?: bool, refusesSave?: bool, abandons?: bool, together?: int, failsToDeactivate?: bool}>
     */
    public static function calls(): iterable
    {
        $two = ['a' => ['write', 'chain a'], 'b' => ['write', 'chain b']];
        yield 'two calls' => ['calls' => $two, 'statuses' => [200, 503]];
        yield 'two calls, kept in memory' => ['calls' => $two, 'statuses' => [200, 503], 'keepActive' => true];
        yield 'two calls without a token' => [
            'calls' => ['a' => ['write'], 'b' => ['write']],
            'statuses' => [200, 503],
        ];
        yield 'two calls of one chain' => [
            'calls' => ['a' => ['write', 'chain'], 'b' => ['write', 'chain']],
            'statuses' => [200, 500, 503], // 500 when one ends while the other is being saved, and cannot wait
            'together' => 2,
        ];
        yield 'a save that the sidecar refuses' => [
            'calls' => $two,
            'statuses' => [200, 500, 503],
            'keepActive' => true,
            'refusesSave' => true,
        ];
        yield 'a call that fails' => [
            'calls' => ['a' => ['write', 'chain a'], 'b' => ['writeAndFail', 'chain b']],
            'statuses' => [200, 500, 503],
        ];
        yield 'a call and a deactivation' => [
            'calls' => ['a' => ['write', 'chain a'], 'goodbye' => ['deactivate']],
            'statuses' => [200, 500, 503],
            'keepActive' => true,
        ];
        yield 'a call and a failed deactivation' => [
            'calls' => ['a' => ['write', 'chain a'], 'deactivation' => ['deactivate']],
            'statuses' => [200, 500, 503],
            'keepActive' => true,
            'failsToDeactivate' => true,
        ];
        yield 'two deactivations' => [
            'calls' => ['goodbye' => ['deactivate'], 'goodbye again' => ['deactivate']],
            'statuses' => [200, 503],
            'keepActive' => true,
            'together' => 0,
        ];
        yield 'a failed nested call and a deactivation' => [
            // Not named `goodbye`: the rollback also undoes what onDeactivation() has written.
            'calls' => ['a' => ['writeAfterAFailedNestedCall', 'chain'], 'deactivation' => ['deactivate']],
            'statuses' => [200, 500, 503],
            'keepActive' => true,
        ];
        yield 'a call whose fiber is destroyed' => [
            'calls' => $two,
            'statuses' => [200, 503],
            'keepActive' => true,
            'abandons' => true,
        ];
        yield 'a nested call whose fiber is destroyed' => [
            'calls' => ['a' => ['writeAfterAFailedNestedCall', 'chain'], 'b' => ['write', 'chain b']],
            'statuses' => [200, 503],
            'keepActive' => true,
            'abandons' => true,
        ];
    }

    /**
     * @param array<string, array{0: string, 1?: string}> $calls method and reentrancy token by name
     * @param list<int> $statuses
     */
    #[DataProvider('calls')]
    public function testACallIsSavedExactlyWhenItSucceedsInEveryOrder(
        array $calls,
        array $statuses,
        bool $keepActive = false,
        bool $refusesSave = false,
        bool $abandons = false,
        int $together = 1,
        bool $failsToDeactivate = false,
    ): void {
        $seen = [];
        ScheduledActor::$running = ScheduledActor::$mostRunning = ScheduledActor::$mostDeactivations = 0;
        $orders = ScheduleExplorer::explore(
            function () use ($calls, $keepActive, $refusesSave, $failsToDeactivate): array {
                ScheduledActor::$failsToDeactivate = $failsToDeactivate;
                $this->store = ['a' => ['text' => 'before']];
                $this->app = $this->app($keepActive);
                ScheduledActor::$callItself = function (): void {
                    try {
                        $this->client->actor->invoke(new ActorReference('1', 'Scheduled'), 'writeAndFail', 'nested');
                    } catch (DaprException) {
                    }
                };
                self::assertSame(200, $this->send('read')->getStatusCode());
                $this->refusesNextSave = $refusesSave;

                $sent = [];
                foreach ($calls as $key => $call) {
                    $sent[$key] = fn(): int => $this->send($call[0], $key, $call[1] ?? null)->getStatusCode();
                }

                return $sent;
            },
            function (array $answers, string $order) use (&$seen, $together): void {
                $seen = [...$seen, ...array_values($answers)];
                $this->refusesNextSave = false;
                foreach (['a', 'b'] as $key) {
                    if ($together > 1 && ($answers[$key] ?? null) === 500) {
                        continue; // The other call may have saved what they share.
                    }
                    self::assertSame(
                        ($answers[$key] ?? null) === 200 ? 'saved' : ['a' => 'before', 'b' => null][$key],
                        $this->store[$key]['text'] ?? null,
                        "Property {$key} after: {$order}",
                    );
                }
                if (in_array(200, [$answers['goodbye'] ?? null, $answers['goodbye again'] ?? null], true)) {
                    self::assertSame(
                        ['text' => 'saved'],
                        $this->store['goodbye'] ?? null,
                        "onDeactivation() after: {$order}",
                    );
                }
                self::assertArrayNotHasKey('nested', $this->store, $order);

                $next = $this->send('read');
                self::assertSame(200, $next->getStatusCode(), "The next call after: {$order}");
                self::assertEquals(
                    $this->store,
                    array_filter(json_decode((string) $next->getBody(), true)),
                    "What the next call sees after: {$order}",
                );
            },
            $abandons,
        );

        $seen = array_values(array_unique($seen));
        sort($seen);
        self::assertSame($statuses, $seen, "In {$orders} orders");
        self::assertSame($together, ScheduledActor::$mostRunning, 'Calls that ran at the same time');
        self::assertLessThanOrEqual(1, ScheduledActor::$mostDeactivations, 'onDeactivation() runs once');
    }

    /** @return iterable<string, array{string}> */
    public static function overlappingCalls(): iterable
    {
        yield 'one that ends while the other is saved' => ['write'];
        yield 'one that saves early while the other is saved' => ['writeAndSave'];
        yield 'one that is already saving when the other ends' => ['save'];
    }

    #[DataProvider('overlappingCalls')]
    public function testOverlappingCallsAreSavedOneAfterTheOther(string $method): void
    {
        $this->app = $this->app(keepActive: true);
        self::assertSame(200, $this->send('read')->getStatusCode());

        $statuses = Concurrent::all(
            fn(): int => $this->send('write', 'a', 'chain')->getStatusCode(),
            fn(): int => $this->send($method, 'b', 'chain')->getStatusCode(),
        );

        self::assertSame([200, 200], $statuses);
        self::assertSame(['a' => ['text' => 'saved'], 'b' => ['text' => 'saved']], $this->store);
    }

    public function testACallThatWaitsToBeSavedDoesNotSaveTheChangesOfAFailedOne(): void
    {
        $this->app = $this->app(keepActive: true);
        self::assertSame(200, $this->send('read')->getStatusCode());

        $statuses = Concurrent::all(
            fn(): int => $this->send('write', 'a', 'chain')->getStatusCode(),
            fn(): int => $this->send('saveAndFail', 'b', 'chain')->getStatusCode(),
        );

        self::assertSame([500, 500], $statuses);
        self::assertArrayNotHasKey('nested', $this->store);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function failingCalls(): iterable
    {
        yield 'it throws' => ['writeAndFail', false];
        yield 'the sidecar refuses to save it' => ['write', true];
    }

    #[DataProvider('failingCalls')]
    public function testAnOverlappingCallCannotSaveTheChangesOfAFailedOne(string $method, bool $refusesSave): void
    {
        $this->app = $this->app(keepActive: true);
        self::assertSame(200, $this->send('read')->getStatusCode());
        $this->refusesNextSave = $refusesSave;
        $failing = new Fiber(fn(): int => $this->send($method, 'a', 'chain')->getStatusCode());
        $overlapping = new Fiber(fn(): int => $this->send('writeAndSave', 'b', 'chain')->getStatusCode());
        $failing->start();
        $overlapping->start();

        foreach ([$failing, $overlapping] as $call) {
            while (!$call->isTerminated()) {
                $call->resume();
            }
            self::assertSame(500, $call->getReturn());
        }

        self::assertSame([], $this->store);
        self::assertSame(200, $this->send('write', 'a')->getStatusCode());
        self::assertSame(['a' => ['text' => 'saved']], $this->store);
    }

    /** The sidecar answers a call at once, so what it reported as saved must not depend on calls that go on. */
    public function testACallThatSucceededKeepsItsWriteWhenAnOverlappingCallFailsLater(): void
    {
        $this->app = $this->app(keepActive: true);
        $calls = array_map(
            fn(string $method, string $key): Fiber => new Fiber(
                fn(): int => $this->send($method, $key, 'chain')->getStatusCode(),
            ),
            ['write', 'write', 'writeAndFail'],
            ['a', 'b', 'nested'],
        );
        $calls[0]->start();
        $calls[0]->resume(); // activated, and has written
        $calls[1]->start();
        $calls[2]->start();

        foreach ([200, 200, 500] as $call => $status) {
            while (!$calls[$call]->isTerminated()) {
                $calls[$call]->resume();
            }
            self::assertSame($status, $calls[$call]->getReturn());
        }

        self::assertSame(['text' => 'saved'], $this->store['a'] ?? null);
        self::assertSame(['text' => 'saved'], $this->store['b'] ?? null);
        self::assertEquals($this->store, array_filter(json_decode((string) $this->send('read')->getBody(), true)));
    }

    /** @return iterable<string, array{Closure(Fiber): void}> what happens to a nested call that waits after its write */
    public static function unfinishedNestedCalls(): iterable
    {
        yield 'its fiber is destroyed' => [static function (Fiber &$nested): void {
            $nested = null;
        }];
        yield 'its rollback still waits' => [static fn(Fiber &$nested): mixed => $nested->resume()];
        yield 'its rollback fails' => [static function (Fiber &$nested): void {
            $nested->resume();
            SlowText::$isReadable = false;
            $nested->resume();
            SlowText::$isReadable = true;
        }];
    }

    /** Both work on the same state, so the outer call would save what the nested one has left behind. */
    #[DataProvider('unfinishedNestedCalls')]
    public function testACallFailsWhenItsNestedCallWasNotRolledBack(Closure $happens): void
    {
        $this->store = ['a' => ['text' => 'before']];
        $this->app = $this->app(keepActive: true);
        $nested = null;
        ScheduledActor::$callItself = function () use (&$nested, $happens): void {
            $nested = new Fiber(fn(): ResponseInterface => $this->send('writeAndFail', 'nested', 'chain'));
            $nested->start();
            $happens($nested);
        };

        self::assertSame(500, $this->send('writeAfterAFailedNestedCall', 'a', 'chain')->getStatusCode());

        if ($nested?->isSuspended()) {
            $nested->resume();
        }
        self::assertSame(['a' => ['text' => 'before']], $this->store);
        self::assertSame(200, $this->send('write', 'a')->getStatusCode());
        self::assertSame(['a' => ['text' => 'saved']], $this->store);
    }

    /** @return iterable<string, array{list<string>, int}> what the called actors do, and how the call ends */
    public static function callsThatLeadBack(): iterable
    {
        yield 'the only one passes the failure on' => [['passes on'], 200];
        yield 'the only one hides the failure' => [['hides'], 500];
        yield 'the only one never answers' => [['no answer'], 500];
        yield 'all pass a failure on' => [['passes on', 'passes on later'], 200];
        yield 'one passes the failure on, and another one succeeds' => [['succeeds', 'passes on'], 500];
        yield 'one succeeds before the next one passes the failure on' => [['succeeds, passes on'], 200];
        yield 'the only one fails before the nested call does' => [['gives up', 'nested call fails'], 500];
        yield 'one hides the failure, and another one fails for its own reason' => [['fails', 'hides'], 500];
    }

    /**
     * The failed nested call has undone the write of the outer one.
     *
     * @param list<string> $others at the same time; those in one string run one after the other
     */
    #[DataProvider('callsThatLeadBack')]
    public function testACallSucceedsAfterAFailedNestedCallOnlyIfItCertainlyLearnedOfIt(array $others, int $status): void
    {
        $this->store = ['a' => ['text' => 'before']];
        $this->app = $this->app(keepActive: true);
        ScheduledActor::$others = array_map(
            fn(string $calls): Closure => function () use ($calls): void {
                foreach (explode(', ', $calls) as $does) {
                    $this->client->actor->invoke(new ActorReference($does, 'Other'), 'call');
                }
            },
            $others,
        );

        self::assertSame($status, $this->send('writeAndCallOthers', 'a', 'chain')->getStatusCode());

        self::assertSame(['a' => ['text' => $status === 200 ? 'saved' : 'before']], $this->store);
        self::assertSame(200, $this->send('write', 'a')->getStatusCode());
        self::assertSame(['a' => ['text' => 'saved']], $this->store);
    }

    public function testACallThatDoesNotWaitForItsFailedNestedCallFails(): void
    {
        $this->app = $this->app(keepActive: true);
        $outer = new Fiber(fn(): int => $this->send('write', 'a', 'chain')->getStatusCode());
        $nested = new Fiber(fn(): int => $this->send('writeAndFail', 'nested', 'chain')->getStatusCode());
        $outer->start();
        $outer->resume(); // activated, and has written
        $nested->start();

        foreach ([$nested, $outer] as $call) {
            while (!$call->isTerminated()) {
                $call->resume();
            }
            self::assertSame(500, $call->getReturn());
        }
        self::assertSame([], $this->store);
    }

    private function other(string $does): PromiseInterface
    {
        if ($does === 'gives up') {
            $this->unfinished = new Fiber(fn(): int => $this->send('writeAndFail', 'nested', 'chain')->getStatusCode());
            $this->unfinished->start();
        } elseif ($does === 'nested call fails') {
            while (!$this->unfinished->isTerminated()) {
                $this->unfinished->resume();
            }
            self::assertSame(500, $this->unfinished->getReturn());
        } elseif ($does === 'succeeds' || $does === 'fails') {
            Concurrent::delay(0.05); // longer than the nested call of another one
        } else {
            Concurrent::delay($does === 'passes on later' ? 0.05 : 0);
            self::assertSame(500, $this->send('writeAndFail', 'nested', 'chain')->getStatusCode());
        }

        return match ($does) {
            'succeeds', 'hides', 'nested call fails' => new FulfilledPromise(new Response(200, [], 'null')),
            'fails', 'gives up', 'passes on', 'passes on later' => new RejectedPromise(DaprException::fromResponse(new Response(500))),
            'no answer' => new RejectedPromise(new SidecarUnavailable('timeout')),
        };
    }

    /** The sidecar. */
    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        if ($method === 'GET') {
            $value = $this->store[basename($path)] ?? null;

            return new FulfilledPromise(
                $value === null ? new Response(204) : new Response(200, [], json_encode($value)),
            );
        }
        if (str_starts_with($path, '/v1.0/actors/Other/')) {
            return $this->other(rawurldecode(explode('/', $path)[4]));
        }
        if (str_contains($path, '/method/')) {
            $response = $this->send(basename($path), json_decode($options['body']), $options['headers']['Dapr-Reentrancy-Id'][0]);

            return $response->getStatusCode() === 200
                ? new FulfilledPromise($response)
                : new RejectedPromise(DaprException::fromResponse($response));
        }
        ScheduleExplorer::pause();
        if ($this->refusesNextSave) {
            $this->refusesNextSave = false;

            return new FulfilledPromise(new Response(500));
        }
        foreach (json_decode($options['body'], true) as ['request' => $write]) {
            $this->store[$write['key']] = $write['value'];
        }

        return new FulfilledPromise(new Response(204));
    }

    private function app(bool $keepActive): DaprAppHandler
    {
        return new DaprAppBuilder()
            ->actors(new ActorConfig(
                ['Scheduled' => ScheduledActor::class],
                reentrantConfig: new ReentrantConfig(),
                keepActive: $keepActive,
            ))
            ->daprClient($this->client = DaprClient::over($this))
            ->logger(new NullLogger())
            ->build();
    }

    private function send(string $method, string $key = '', ?string $token = null): ResponseInterface
    {
        $headers = $token === null ? [] : ['Dapr-Reentrancy-Id' => $token];

        return $this->app->handle(
            $method === 'deactivate'
                ? new ServerRequest('DELETE', '/actors/Scheduled/1', $headers)
                : new ServerRequest('PUT', "/actors/Scheduled/1/method/{$method}", $headers, json_encode($key)),
        );
    }
}
