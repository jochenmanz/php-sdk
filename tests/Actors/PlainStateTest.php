<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Closure;
use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorState;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\PlainState;
use Dapr\Actors\ReentrantConfig;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Tests\Mocks\VirtualSidecar;
use DateTimeImmutable;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class PlainAddress
{
    public string $city = '';
    public ?PlainAddress $previous = null;
}

enum PlainStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
}

/** The same keys as {@see TodayCart}. */
class PlainCart
{
    public array $items = [];
    public ?PlainAddress $address = null;
    public ?DateTimeImmutable $created = null;
    public ?\DateTime $changed = null;
    public float $total = 0.0;
    public ?string $price = null;
    public int $count = 0;
    public PlainStatus $status = PlainStatus::Open;
    public mixed $extra = null;
    public string $owner;
}

final class TodayCart extends ActorState
{
    public array $items = [];
    public ?PlainAddress $address = null;
    public ?DateTimeImmutable $created = null;
    public ?\DateTime $changed = null;
    public float $total = 0.0;
    public ?string $price = null;
    public int $count = 0;
    public PlainStatus $status = PlainStatus::Open;
    public mixed $extra = null;
    public string $owner;
}

#[ActorInterface]
interface CartCalls
{
    public function call(string $name): mixed;
}

final class PlainCartActor extends AbstractActor implements CartCalls
{
    use PlainState;

    /** @var array<string, Closure> */
    public static array $methods = [];

    #[\Override]
    public function call(string $name): mixed
    {
        return self::$methods[$name]($this->state(PlainCart::class), $this->saveState(...), $this->state(...));
    }
}

final class TodayCartActor extends AbstractActor implements CartCalls
{
    public function __construct(
        string $id,
        private readonly TodayCart $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function call(string $name): mixed
    {
        return PlainCartActor::$methods[$name]($this->state, $this->state->saveState(...));
    }
}

/** EXPERIMENT, see EXPERIMENT.md: checks 1 to 4 against a simulated sidecar. */
final class PlainStateTest extends TestCase
{
    /** @var array<string, string> JSON by key: what the state store has */
    private array $store = [];
    /** @var list<list<array>> the transactions */
    private array $commits = [];
    /** What the next transactions answer; 204 when empty. A negative status is one after which the store has the values. */
    private array $commitStatuses = [];
    /** @var list<string> */
    private array $errors = [];
    private VirtualSidecar $sidecar;

    #[\Override]
    protected function setUp(): void
    {
        PlainCartActor::$methods = [];
        $this->sidecar = new VirtualSidecar(['state' => 5], answers: $this->answer(...));
        Scheduler::get()->attach($this->sidecar);
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    // Check 1

    public function testChangesInsideArraysAndNestedObjectsAreSaved(): void
    {
        $this->store = [
            'items' => '["a"]',
            'address' => '{"city":"Köln","previous":{"city":"Ulm","previous":null}}',
            'changed' => '"2026-01-01T10:00:00.000000+00:00"',
        ];
        $this->turn(static function (PlainCart $cart): void {
            $cart->items[] = 'b';
            $cart->address->previous->city = 'Bonn';
            $cart->changed->modify('+1 day');
        });

        self::assertSame(
            [
                ['upsert', 'items', ['a', 'b']],
                ['upsert', 'address', ['city' => 'Köln', 'previous' => ['city' => 'Bonn', 'previous' => null]]],
                ['upsert', 'changed', '2026-01-02T10:00:00.000000+00:00'],
            ],
            $this->operations(),
        );
    }

    public function testAnAppendedValueIsSeenByTheNullCoalescingOperator(): void
    {
        $this->turn(static function (PlainCart $cart): void {
            $cart->extra[] = 'a';
            $cart->extra = [...($cart->extra ?? []), 'b'];
        });

        self::assertSame([['upsert', 'extra', ['a', 'b']]], $this->operations());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function unchanged(): iterable
    {
        yield 'nothing stored' => [[]];
        yield 'written by this SDK' => [[
            'created' => '"2026-01-01T10:00:00.123456+02:00"',
            'changed' => '"2026-01-01T10:00:00.000000+00:00"',
            'total' => '0.1',
            'price' => '"19.90"',
            'status' => '"paid"',
        ]];
        yield 'written by another SDK' => [[
            'created' => '"2026-01-01T10:00:00Z"',
            'changed' => '"2026-01-01T10:00:00.1234567+02:00"',
            'total' => '10',
            'count' => '3.0',
            'items' => '[1.50, 1e2, 0.30000000000000004, 12345678901234567890, {"a": {}}]',
            'extra' => '1.0',
            'address' => '{"previous":null,  "city":"\u00dcm"}',
        ]];
        yield 'more digits than a float has' => [['total' => '0.12345678901234567890123']];
    }

    /** @param array<string, string> $store */
    #[DataProvider('unchanged')]
    public function testAnUnchangedObjectWritesNothing(array $store): void
    {
        $this->store = $store;
        $this->turn(static fn(PlainCart $cart): string => json_encode([$cart->created, $cart->total, $cart->items]));

        self::assertSame([], $this->commits);
    }

    public function testAnObjectThatWasChangedAndChangedBackWritesNothing(): void
    {
        $this->store = ['total' => '0.3'];
        $this->turn(static function (PlainCart $cart): void {
            $cart->total = 5.5;
            $cart->created = new DateTimeImmutable('2026-01-01');
            $cart->total = 0.3;
            $cart->created = null;
        });

        self::assertSame([], $this->commits);
    }

    // Check 2

    public function testUnsetDeletesTheKeyAndTheDefaultReturns(): void
    {
        $this->store = ['count' => '3', 'owner' => '"ada"'];
        $app = $this->app(keepActive: true);
        $this->turn(static function (PlainCart $cart): void {
            unset($cart->count, $cart->owner);
        }, $app);
        $after = $this->turn(static fn(PlainCart $cart): array => [$cart->count, isset($cart->owner)], $app);

        self::assertSame([['delete', 'count', null], ['delete', 'owner', null]], $this->operations());
        self::assertSame([], $this->store);
        self::assertSame([0, false], $after);
        self::assertCount(1, $this->commits, 'the default is no change');
    }

    public function testBothVersionsReadWhatTheOtherHasStored(): void
    {
        $write = static function (PlainCart|TodayCart $cart): void {
            $address = new PlainAddress();
            $address->city = 'Köln';
            $cart->items = ['a', ['sku' => 'b', 'price' => 1.5]];
            $cart->address = $address;
            $cart->created = new DateTimeImmutable('2026-01-01T10:00:00.5+02:00');
            $cart->total = 19.99;
            $cart->price = '19.90';
            $cart->count = 3;
            $cart->status = PlainStatus::Paid;
            $cart->owner = 'ada';
        };
        $read = static fn(PlainCart|TodayCart $cart): array => [
            $cart->items, $cart->address->city, $cart->created->format('c u'), $cart->total, $cart->price, $cart->count,
            $cart->status->value, $cart->owner, $cart->extra,
        ];

        $this->turn($write, type: 'Today');
        $byToday = $this->store;
        $plainReads = $this->turn($read);
        $this->store = [];
        $this->turn($write);
        $byPlain = $this->store;
        $todayReads = $this->turn($read, type: 'Today');

        self::assertCount(8, $byToday);
        self::assertEquals($byToday, $byPlain, 'the same JSON');
        self::assertSame($todayReads, $plainReads);
        self::assertSame('Köln', $plainReads[1]);
    }

    /** Today nothing checks the type of an assignment, so such data can exist. */
    public function testAValueOfAnotherTypeThatTodaysVersionHasStoredFailsTheWholeCall(): void
    {
        $this->turn(static function (TodayCart $cart): void {
            $cart->count = 'many';
            $cart->price = '5';
        }, type: 'Today');
        self::assertSame('"many"', $this->store['count']);

        self::assertSame('5', $this->turn(static fn(TodayCart $cart): string => $cart->price, type: 'Today'));
        $response = $this->send('Plain', static fn(PlainCart $cart): string => $cart->price);
        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString("'count' does not fit", implode($this->errors));
    }

    // Check 3

    /** @return iterable<string, array{string}> */
    public static function versions(): iterable
    {
        yield 'today' => ['Today'];
        yield 'plain' => ['Plain'];
    }

    #[DataProvider('versions')]
    public function testANestedCallSeesTheChangesOfTheOuterOne(string $type): void
    {
        $app = $this->app();
        $seen = null;
        PlainCartActor::$methods['inner'] = static function (PlainCart|TodayCart $cart) use (&$seen): void {
            $seen = $cart->items;
            $cart->count = 2;
        };
        $count = $this->turn(function (PlainCart|TodayCart $cart) use ($app, $type): int {
            $cart->items = ['outer'];
            self::assertSame(200, $this->nested($app, $type)->getStatusCode());

            return $cart->count;
        }, $app, $type);

        self::assertSame(['outer'], $seen);
        self::assertSame(2, $count);
        self::assertSame(['items' => '["outer"]', 'count' => '2'], $this->store);
        self::assertCount(1, $this->commits);
    }

    /** The old values are those that were saved last, in both versions: changes of the outer call are lost too. */
    #[DataProvider('versions')]
    public function testAFailedNestedCallGivesTheObjectItsOldValuesAgain(string $type): void
    {
        $this->store = ['items' => '["saved"]', 'address' => '{"city":"Ulm","previous":null}', 'count' => '1'];
        $app = $this->app();
        PlainCartActor::$methods['inner'] = static function (PlainCart|TodayCart $cart): void {
            $cart->items = ['inner'];
            $cart->address = null;
            unset($cart->count);
            $cart->owner = 'inner';
            throw new \RuntimeException('inner');
        };
        $after = $this->turn(function (PlainCart|TodayCart $cart) use ($app, $type): array {
            $cart->items = ['outer'];
            self::assertSame(500, $this->nested($app, $type)->getStatusCode());
            $after = [$cart->items, $cart->address->city, $cart->count, isset($cart->owner)];
            $cart->price = 'after';

            return $after;
        }, $app, $type);

        self::assertSame([['saved'], 'Ulm', 1, false], $after);
        self::assertSame([['upsert', 'price', 'after']], $this->operations());
    }

    /** A variable that still holds a nested object from before a rollback no longer belongs to the state. */
    public function testANestedObjectThatWasRolledBackIsAnotherObject(): void
    {
        $this->store = ['address' => '{"city":"Ulm","previous":null}'];
        $app = $this->app();
        PlainCartActor::$methods['inner'] = static function (PlainCart $cart): void {
            $cart->address->city = 'inner';
            throw new \RuntimeException('inner');
        };
        $this->turn(function (PlainCart $cart) use ($app): void {
            $address = $cart->address;
            $this->nested($app, 'Plain');
            self::assertNotSame($address, $cart->address);
            $address->city = 'lost';
        }, $app);

        self::assertSame([], $this->commits);
    }

    public function testAFailedCallWritesNothingAndTheNextOneReadsTheStore(): void
    {
        $this->store = ['items' => '["saved"]'];
        $app = $this->app(keepActive: true);
        $response = $this->send('Plain', static function (PlainCart $cart): void {
            $cart->items[] = 'x';
            throw new \RuntimeException('no');
        }, $app);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame([], $this->commits);
        self::assertSame(['saved'], $this->turn(static fn(PlainCart $cart): array => $cart->items, $app));
    }

    // Check 4

    #[DataProvider('keeping')]
    public function testAWriteDuringTheLastSaveIsReportedAndUndone(bool $keepActive): void
    {
        $app = $this->app($keepActive);
        $leaked = null;
        Concurrent::all(
            function () use ($app, &$leaked): void {
                $this->turn(static function (PlainCart $cart) use (&$leaked): void {
                    $cart->items[] = 'first';
                    $cart->count = 1;
                    $leaked = $cart;
                }, $app);
            },
            function () use (&$leaked): void {
                while (!in_array('state', $this->sidecar->requested, true)) {
                    Concurrent::delay(0.0001);
                }
                self::assertSame([], $this->commits, 'the save is on its way');
                $leaked->items[] = 'late';
            },
        );

        self::assertCount(1, $this->commits);
        self::assertSame('["first"]', $this->store['items']);
        self::assertSame(['first'], $leaked->items);
        self::assertCount(1, $this->errors);
        self::assertStringContainsString('Not saved: items', $this->errors[0]);
    }

    /** @return iterable<string, array{bool}> */
    public static function keeping(): iterable
    {
        yield 'dropped after the call' => [false];
        yield 'kept active' => [true];
    }

    public function testAWriteDuringAnEarlySaveIsSavedAtTheEndOfTheCall(): void
    {
        $this->turn(static function (PlainCart $cart, Closure $save): void {
            $cart->items[] = 'first';
            Concurrent::all($save, static function () use ($cart): void {
                $cart->items[] = 'second';
            });
        });

        self::assertSame([], $this->errors);
        self::assertSame(
            [[['upsert', 'items', ['first']]], [['upsert', 'items', ['first', 'second']]]],
            array_map(self::simplify(...), $this->commits),
        );
    }

    /** The store may have the value of a save that failed, so going back to the old value is a change. */
    public function testAValueThatIsSetBackAfterAFailedEarlySaveIsWritten(): void
    {
        $this->store = ['count' => '1'];
        $this->commitStatuses = [500];
        $this->turn(static function (PlainCart $cart, Closure $save): void {
            $cart->count = 2;
            try {
                $save();
            } catch (\Dapr\Exceptions\DaprException) {
            }
            $cart->count = 1;
        });

        self::assertSame([['upsert', 'count', 1]], self::simplify($this->commits[1]));
    }

    /** Both versions read the store again, because they cannot know what it has. */
    #[DataProvider('versions')]
    public function testARollbackAfterASaveOfUnknownOutcomeReadsTheStoreAgain(string $type): void
    {
        $this->store = ['count' => '1'];
        $this->commitStatuses = [-500];
        $app = $this->app();
        PlainCartActor::$methods['inner'] = static fn() => throw new \RuntimeException('inner');
        $count = $this->turn(function (PlainCart|TodayCart $cart, Closure $save) use ($app, $type): int {
            $cart->count = 2;
            try {
                $save();
            } catch (\Dapr\Exceptions\DaprException) {
            }
            $this->nested($app, $type);

            return $cart->count;
        }, $app, $type);

        self::assertSame(2, $count);
        self::assertSame('2', $this->store['count']);
    }

    public function testAStateThatIsLoadedDuringASaveIsNotTakenForSaved(): void
    {
        $this->store = ['history' => '["a","b"]'];
        $history = new class {
            public array $history = [];
        };
        $app = $this->app();
        PlainCartActor::$methods['inner'] = static fn() => throw new \RuntimeException('inner');
        $this->turn(function (PlainCart $cart, Closure $save, Closure $state) use ($app, $history): void {
            $cart->count = 1;
            Concurrent::all($save, static fn() => $state($history::class));
            $this->nested($app, 'Plain');
            $state($history::class)->history[] = 'c';
        }, $app);

        self::assertSame('["a","b","c"]', $this->store['history']);
        self::assertSame(
            [[['upsert', 'count', 1]], [['upsert', 'history', ['a', 'b', 'c']]]],
            array_map(self::simplify(...), $this->commits),
        );
    }

    #[DataProvider('versions')]
    public function testAValueWithoutJsonIsRolledBack(string $type): void
    {
        $this->store = ['price' => '"1.50"'];
        $app = $this->app();
        PlainCartActor::$methods['inner'] = static function (PlainCart|TodayCart $cart): void {
            $cart->price = "\xff";
            throw new \RuntimeException('inner');
        };
        $price = $this->turn(function (PlainCart|TodayCart $cart) use ($app, $type): string {
            $this->nested($app, $type);

            return $cart->price;
        }, $app, $type);

        self::assertSame('1.50', $price);
    }

    public function testPromotedAndComputedPropertiesAreSupported(): void
    {
        $class = (new class {
            public int $double {
                get => 2 * $this->count;
            }

            public function __construct(
                public int $count = 4,
            ) {}
        })::class;
        $app = $this->app(keepActive: true);
        $double = $this->turn(static function (PlainCart $cart, Closure $save, Closure $state) use ($class): int {
            $state($class)->count++;

            return $state($class)->double;
        }, $app);
        self::assertSame(10, $double);
        self::assertSame(['count' => '5'], $this->store);

        $this->turn(static function (PlainCart $cart, Closure $save, Closure $state) use ($class): void {
            unset($state($class)->count);
        }, $app);
        self::assertSame([], $this->store);
        self::assertSame(4, $this->turn(static fn($cart, $save, Closure $state): int => $state($class)->count, $app));
    }

    public function testAReadonlyPropertyIsRefused(): void
    {
        $class = (new class {
            public readonly int $count;
        })::class;

        self::assertSame(500, $this->send('Plain', static fn($cart, $save, Closure $state) => $state($class))->getStatusCode());
        self::assertStringContainsString('is readonly', implode($this->errors));
    }

    public function testTwoTasksThatLoadTheStateGetTheSameObject(): void
    {
        $this->store = ['items' => '["saved"]'];
        $this->turn(static function (PlainCart $cart, Closure $save, Closure $state): void {
            $class = (new class extends PlainCart {})::class;
            [$one, $two] = Concurrent::all(static fn() => $state($class), static fn() => $state($class));
            self::assertSame($one, $two);
        });
    }

    /** So a class with a large property can be split without touching the stored data. */
    public function testAnActorLoadsOnlyTheStateItAsksForAndSavesAllOfItTogether(): void
    {
        $this->store = ['history' => '["old"]', 'count' => '1'];
        $history = new class {
            public array $history = [];
        };
        $this->turn(static fn(PlainCart $cart): int => ++$cart->count);
        self::assertNotContains('history', $this->sidecar->requested);
        $this->commits = [];
        $this->turn(static function (PlainCart $cart, Closure $save, Closure $state) use ($history): void {
            $cart->count++;
            $state($history::class)->history[] = 'new';
        });

        self::assertSame([['upsert', 'count', 3], ['upsert', 'history', ['old', 'new']]], $this->operations());
    }

    /**
     * With several PHP processes, a call that comes back runs in another one. Today the outer call then still reads the new
     * value of a property that it has not used before; a plain object was loaded as a whole and has the old one.
     */
    #[DataProvider('versions')]
    public function testAChangeByAnotherProcessDuringTheCall(string $type): void
    {
        $this->store = ['price' => '"old"', 'count' => '1'];
        $price = $this->turn(function (PlainCart|TodayCart $cart): string {
            $cart->count++;
            $this->store['price'] = '"new"';

            return $cart->price;
        }, type: $type);

        self::assertSame($type === 'Today' ? 'new' : 'old', $price);
        self::assertSame('"new"', $this->store['price'], 'neither version overwrites it');
    }

    public function testTwoStatesThatChangeTheSameKeyAreRefused(): void
    {
        $response = $this->send('Plain', static function (PlainCart $cart, Closure $save, Closure $state): void {
            $cart->count = 1;
            $state((new class extends PlainCart {})::class)->count = 2;
        });

        self::assertSame(500, $response->getStatusCode());
        self::assertSame([], $this->commits);
    }

    private function app(bool $keepActive = false): DaprAppHandler
    {
        return new DaprAppBuilder()
            ->actorConfig(new ActorConfig(
                ['Plain' => PlainCartActor::class, 'Today' => TodayCartActor::class],
                reentrantConfig: new ReentrantConfig(),
                keepActive: $keepActive,
            ))
            ->transport($this->sidecar)
            ->logger(new class($this->errors) extends AbstractLogger {
                /** @param list<string> $errors */
                public function __construct(
                    private array &$errors,
                ) {}

                #[\Override]
                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    if ($level !== 'error') {
                        return;
                    }
                    $values = array_filter($context, is_string(...));
                    $failure = $context['exception'] ?? null;
                    $this->errors[] = strtr((string) $message, array_combine(
                        array_map(static fn(string $key): string => "{{$key}}", array_keys($values)),
                        $values,
                    )) . ($failure instanceof \Throwable ? $failure->getMessage() . $failure->getPrevious()?->getMessage() : '');
                }
            })
            ->build();
    }

    private function send(string $type, Closure $method, ?DaprAppHandler $app = null): \Psr\Http\Message\ResponseInterface
    {
        PlainCartActor::$methods['outer'] = $method;

        return ($app ?? $this->app())->handle($this->request($type, 'outer'));
    }

    private function turn(Closure $method, ?DaprAppHandler $app = null, string $type = 'Plain'): mixed
    {
        $response = $this->send($type, $method, $app);
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body . implode("\n", $this->errors));

        return $body === '' ? null : json_decode($body, true);
    }

    /** The call that comes back through another actor, with the token of the call chain. */
    private function nested(DaprAppHandler $app, string $type): \Psr\Http\Message\ResponseInterface
    {
        return $app->handle($this->request($type, 'inner'));
    }

    private function request(string $type, string $method): ServerRequest
    {
        return new ServerRequest('PUT', "/actors/{$type}/1/method/call", ['Dapr-Reentrancy-Id' => 'chain'], json_encode($method));
    }

    /** @return array{0: int, 1: string, 2?: array<string, string>} */
    private function answer(string $path, string $body): array
    {
        if (!str_ends_with($path, '/state')) {
            $json = $this->store[basename($path)] ?? null;

            return $json === null ? [204, ''] : [200, $json, ['Content-Type' => 'application/json']];
        }
        $operations = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $this->commits[] = $operations;
        $status = array_shift($this->commitStatuses) ?? 204;
        if ($status > 0 && $status !== 204) {
            return [$status, '{"errorCode":"ERR_BOOM","message":"no"}'];
        }
        foreach ($operations as ['operation' => $operation, 'request' => $request]) {
            if ($operation === 'delete') {
                unset($this->store[$request['key']]);
                continue;
            }
            $this->store[$request['key']] = json_encode($request['value'], JSON_UNESCAPED_UNICODE);
        }

        return $status === 204 ? [204, ''] : [-$status, '{"errorCode":"ERR_BOOM","message":"no"}'];
    }

    /** @return list<array{string, string, mixed}> of the only transaction */
    private function operations(): array
    {
        self::assertCount(1, $this->commits);

        return self::simplify($this->commits[0]);
    }

    /** @return list<array{string, string, mixed}> */
    private static function simplify(array $operations): array
    {
        return array_map(static fn(array $operation): array => [
            $operation['operation'],
            $operation['request']['key'],
            $operation['request']['value'] ?? null,
        ], $operations);
    }
}
