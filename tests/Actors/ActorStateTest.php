<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Actors\ObjectFactory;
use Dapr\Actors\ReentrantConfig;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Tests\Fixtures\HostedActors\HostedReusingFactory;
use Dapr\Tests\Mocks\VirtualSidecar;
use DateTimeImmutable;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class CartAddress
{
    public string $city = '';
    public ?CartAddress $previous = null;
}

enum CartStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
}

class Cart
{
    public array $items = [];
    public ?CartAddress $address = null;
    public ?DateTimeImmutable $created = null;
    public ?\DateTime $changed = null;
    public float $total = 0.0;
    public ?string $price = null;
    public int $count = 0;
    public CartStatus $status = CartStatus::Open;
    public mixed $extra = null;
    public string $owner;
}

#[ActorInterface]
interface CartActorApi
{
    public function call(string $name): mixed;
}

final class CartActor extends Actor implements CartActorApi
{
    /** @var array<string, Closure> */
    public static array $methods = [];

    #[\Override]
    public function call(string $name): mixed
    {
        return self::$methods[$name]($this->state(Cart::class), $this->saveState(...), $this->state(...), $this->rollBack(...));
    }
}

final class ActorStateTest extends TestCase
{
    /** @var array<string, string> JSON by key: what the state store has */
    private array $store = [];
    /** @var list<list<array>> the transactions */
    private array $commits = [];
    /** What the next transactions answer; 204 when empty. A negative status is one after which the store has the values. */
    private array $commitStatuses = [];
    private bool $isReadable = true;
    /** @var list<string> */
    private array $errors = [];
    private VirtualSidecar $sidecar;
    private DaprClient $client;
    private DaprAppHandler $app;

    #[\Override]
    protected function setUp(): void
    {
        CartActor::$methods = [];
        $this->sidecar = new VirtualSidecar(['state' => 5], answers: $this->answer(...));
        Scheduler::get()->attach($this->sidecar);
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    public function testChangesInsideArraysAndNestedObjectsAreSaved(): void
    {
        $this->store = [
            'items' => '["a"]',
            'address' => '{"city":"Köln","previous":{"city":"Ulm","previous":null}}',
            'changed' => '"2026-01-01T10:00:00.000000+00:00"',
        ];
        $this->turn(static function (Cart $cart): void {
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

    /** @return iterable<string, array{array<string, string>}> */
    public static function unchanged(): iterable
    {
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
        $this->turn(static fn(Cart $cart): string => json_encode([$cart->created, $cart->total, $cart->items]));

        self::assertSame([], $this->commits);
    }

    public function testUnsetDeletesTheKeyAndTheDefaultReturns(): void
    {
        $this->store = ['count' => '3', 'owner' => '"ada"'];
        $app = $this->app(keepActive: true);
        $this->turn(static function (Cart $cart, Closure $save): void {
            unset($cart->count, $cart->owner);
            $save();
            self::assertSame(0, $cart->count, 'in the same call');
        }, $app);
        $after = $this->turn(static fn(Cart $cart): array => [$cart->count, isset($cart->owner)], $app);

        self::assertSame([['delete', 'count', null], ['delete', 'owner', null]], $this->operations());
        self::assertSame([], $this->store);
        self::assertSame([0, false], $after);
        self::assertCount(1, $this->commits, 'the default is no change');
    }

    /** Apps have stored such data with 1.x, so neither the keys nor the JSON may change. */
    public function testTheStoredFormatStaysTheSame(): void
    {
        $this->turn(static function (Cart $cart): void {
            $address = new CartAddress();
            $address->city = 'Köln';
            $cart->items = ['a', ['sku' => 'b', 'price' => 1.5]];
            $cart->address = $address;
            $cart->created = new DateTimeImmutable('2026-01-01T10:00:00.5+02:00');
            $cart->total = 19.99;
            $cart->price = '19.90';
            $cart->count = 3;
            $cart->status = CartStatus::Paid;
            $cart->owner = 'ada';
        });

        self::assertEquals([
            'items' => '["a",{"sku":"b","price":1.5}]',
            'address' => '{"city":"Köln","previous":null}',
            'created' => '"2026-01-01T10:00:00.500000+02:00"',
            'total' => '19.99',
            'price' => '"19.90"',
            'count' => '3',
            'status' => '"paid"',
            'owner' => '"ada"',
        ], $this->store);
        $read = $this->turn(static fn(Cart $cart): array => [
            $cart->items,
            $cart->address->city,
            $cart->created->format('c u'),
            $cart->total,
            $cart->status->value,
        ]);
        self::assertSame(
            [['a', ['sku' => 'b', 'price' => 1.5]], 'Köln', '2026-01-01T10:00:00+02:00 500000', 19.99, 'paid'],
            $read,
        );
    }

    /** 1.x did not check the types of properties, so it may have stored such data. */
    #[TestWith(['count', '"many"'])]
    #[TestWith(['created', '"never"'])]
    #[TestWith(['status', '"lost"'])]
    public function testAStoredValueOfAnotherTypeFailsTheCallAndIsNamedInTheLog(string $name, string $json): void
    {
        $this->store = [$name => $json, 'price' => '"5"'];

        $response = $this->send(static fn(Cart $cart): string => $cart->price);

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString("'{$name}' does not fit", implode($this->errors));
    }

    public function testANestedCallSeesTheChangesOfTheOuterOne(): void
    {
        $app = $this->app();
        $seen = null;
        CartActor::$methods['inner'] = static function (Cart $cart) use (&$seen): void {
            $seen = $cart->items;
            $cart->count = 2;
        };
        $count = $this->turn(function (Cart $cart) use ($app): int {
            $cart->items = ['outer'];
            self::assertSame(200, $this->nested());

            return $cart->count;
        }, $app);

        self::assertSame(['outer'], $seen);
        self::assertSame(2, $count);
        self::assertSame(['items' => '["outer"]', 'count' => '2'], $this->store);
        self::assertCount(1, $this->commits);
    }

    /** The old values are those that were saved last: changes of the outer call are lost too. */
    public function testAFailedNestedCallGivesTheObjectItsOldValuesAgain(): void
    {
        $this->store = ['items' => '["saved"]', 'address' => '{"city":"Ulm","previous":null}', 'count' => '1'];
        $app = $this->app();
        CartActor::$methods['inner'] = static function (Cart $cart): void {
            $cart->items = ['inner'];
            $cart->address = null;
            unset($cart->count);
            $cart->owner = 'inner';
            throw new \RuntimeException('inner');
        };
        $after = $this->turn(function (Cart $cart) use ($app): array {
            $cart->items = ['outer'];
            self::assertSame(500, $this->nested());
            $after = [$cart->items, $cart->address->city, $cart->count, isset($cart->owner)];
            $cart->price = 'after';

            return $after;
        }, $app);

        self::assertSame([['saved'], 'Ulm', 1, false], $after);
        self::assertSame([['upsert', 'price', 'after']], $this->operations());
    }

    public function testAWriteDuringTheLastSaveIsReportedAndUndone(): void
    {
        $app = $this->app(keepActive: true);
        $leaked = null;
        Concurrent::all(
            function () use ($app, &$leaked): void {
                $this->turn(static function (Cart $cart) use (&$leaked): void {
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

    public function testAWriteDuringAnEarlySaveIsSavedAtTheEndOfTheCall(): void
    {
        $this->turn(static function (Cart $cart, Closure $save): void {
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

    public function testAChangeThroughAReferenceAfterAnEarlySaveIsSaved(): void
    {
        $this->turn(static function (Cart $cart, Closure $save): void {
            $cart->items = [['sku' => 'first']];
            $sku = &$cart->items[0]['sku'];
            $save();
            $sku = 'second';
        });

        self::assertSame(
            [[['upsert', 'items', [['sku' => 'first']]]], [['upsert', 'items', [['sku' => 'second']]]]],
            array_map(self::simplify(...), $this->commits),
        );
    }

    /** The store may have the value of a save that failed, so going back to the old value is a change. */
    public function testAValueThatIsSetBackAfterAFailedEarlySaveIsWritten(): void
    {
        $this->store = ['count' => '1'];
        $this->commitStatuses = [500];
        $this->turn(static function (Cart $cart, Closure $save): void {
            $cart->count = 2;
            try {
                $save();
            } catch (\Dapr\Exceptions\DaprException) {
            }
            $cart->count = 1;
        });

        self::assertSame([['upsert', 'count', 1]], self::simplify($this->commits[1]));
    }

    public function testDuringASaveARollbackIsRefusedAndASecondSaveWaits(): void
    {
        $refused = [];
        $this->turn(static function (Cart $cart, Closure $save, Closure $state, Closure $rollBack) use (&$refused): void {
            $cart->count = 1;
            Concurrent::all($save, static function () use ($cart, $save, $rollBack, &$refused): void {
                $cart->price = '2.00';
                try {
                    $rollBack();
                } catch (IllegalStateTransition) {
                    $refused[] = $cart->price;
                }
                $save();
            });
        });

        self::assertSame(['2.00'], $refused);
        self::assertSame(
            [[['upsert', 'count', 1]], [['upsert', 'price', '2.00']]],
            array_map(self::simplify(...), $this->commits),
        );
    }

    public function testAWriteWhileARollbackReadsTheStoreIsKept(): void
    {
        $this->store = ['count' => '1'];
        $this->commitStatuses = [-500];
        $this->turn(static function (Cart $cart, Closure $save, Closure $state, Closure $rollBack): void {
            $cart->count = 2;
            try {
                $save();
            } catch (\Dapr\Exceptions\DaprException) {
            }
            Concurrent::all($rollBack, static function () use ($cart): void {
                $cart->count = 7;
            });
        });

        self::assertSame(['count' => '7'], $this->store);
    }

    /** An application's factory may return the same actor again. */
    public function testAReusedActorDoesNotKeepTheStateOfAFailedCall(): void
    {
        $app = $this->app(factory: new HostedReusingFactory(new ConstructorObjectFactory()));
        $this->send(static function (Cart $cart): void {
            $cart->count = 99;
            throw new \RuntimeException('no');
        }, $app);
        $this->turn(static function (Cart $cart): void {
            $cart->price = '1.00';
        }, $app);

        self::assertSame(['price' => '"1.00"'], $this->store);
    }

    /** @param array<string, string> $store */
    #[TestWith([['count' => '1'], 2, -500, 2])]
    #[TestWith([['count' => '1'], 2, 500, 1])]
    #[TestWith([['count' => '1'], null, -500, 0])]
    public function testARollbackAfterASaveOfUnknownOutcomeReadsTheStoreAgain(array $store, ?int $value, int $status, int $expected): void
    {
        $this->store = $store;
        $this->commitStatuses = [$status];
        $app = $this->app();
        CartActor::$methods['inner'] = static fn() => throw new \RuntimeException('inner');
        $count = $this->turn(function (Cart $cart, Closure $save) use ($app, $value): int {
            $cart->count = $value ?? 0;
            if ($value === null) {
                unset($cart->count);
            }
            try {
                $save();
            } catch (\Dapr\Exceptions\DaprException) {
            }
            $this->nested();

            return $cart->count;
        }, $app);

        self::assertSame($expected, $count);
        self::assertSame($expected, (int) ($this->store['count'] ?? 0));
    }

    public function testACallFailsWhenTheRollbackCannotReadTheStore(): void
    {
        $this->commitStatuses = [500];
        CartActor::$methods['inner'] = static fn() => throw new \RuntimeException('inner');
        $response = $this->send(function (Cart $cart, Closure $save): void {
            $cart->count = 2;
            try {
                $save();
            } catch (\Dapr\Exceptions\DaprException) {
            }
            $this->isReadable = false;
            $this->nested();
            $cart->price = '1.00';
        });

        self::assertSame(500, $response->getStatusCode());
        self::assertSame([], $this->store, 'Nobody knows which values the object should have, so nothing is saved');
    }

    public function testAStateThatIsLoadedDuringASaveIsNotTakenForSaved(): void
    {
        $this->store = ['history' => '["a","b"]'];
        $history = new class {
            public array $history = [];
        };
        $app = $this->app();
        CartActor::$methods['inner'] = static fn() => throw new \RuntimeException('inner');
        $this->turn(function (Cart $cart, Closure $save, Closure $state) use ($app, $history): void {
            $cart->count = 1;
            Concurrent::all($save, static fn() => $state($history::class));
            $this->nested();
            $state($history::class)->history[] = 'c';
        }, $app);

        self::assertSame('["a","b","c"]', $this->store['history']);
        self::assertSame(
            [[['upsert', 'count', 1]], [['upsert', 'history', ['a', 'b', 'c']]]],
            array_map(self::simplify(...), $this->commits),
        );
    }

    public function testPromotedAndComputedPropertiesCanBeUsed(): void
    {
        $class = (new class {
            public int $double {
                get => 2 * $this->number;
            }
            public string $last {
                get => $this->names[array_key_last($this->names)]; // fails while there is none
            }
            public string $name {
                set {
                    $this->names[] = $value;
                }
            }
            /** @var list<string> */
            public array $names = [];

            public function __construct(
                public int $number = 4,
            ) {}
        })::class;
        $app = $this->app(keepActive: true);
        $double = $this->turn(static function (Cart $cart, Closure $save, Closure $state) use ($class): int {
            $state($class)->number++;

            return $state($class)->double;
        }, $app);
        self::assertSame(10, $double);
        self::assertSame(['number' => '5'], $this->store);

        $this->turn(static function (Cart $cart, Closure $save, Closure $state) use ($class): void {
            unset($state($class)->number);
        }, $app);
        self::assertSame([], $this->store);
        self::assertSame(4, $this->turn(static fn($cart, $save, Closure $state): int => $state($class)->number, $app));
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function unusable(): iterable
    {
        yield 'readonly property' => [(new class {
            public readonly int $count;
        })::class, 'is readonly'];
        yield 'default from the constructor' => [(new class {
            public string $name;
            public string $note = 'none';
            public int $count = 0;

            public function __construct()
            {
                $this->count = 1;
            }
        })::class, 'put it on the property'];
        yield 'property with a hook' => [(new class {
            public string $tag = '' {
                set => "#{$value}";
            }
        })::class, 'has a hook'];
        yield 'constructor with an argument' => [(new class(1) {
            public int $count = 0;

            public function __construct(int $start) {}
        })::class, 'without constructor arguments'];
        yield 'no public property' => [(new class {
            private array $items = [];
        })::class, 'no public property'];
    }

    /** @param class-string $class */
    #[DataProvider('unusable')]
    public function testAClassThatCannotHoldStateIsRefused(string $class, string $reason): void
    {
        self::assertSame(500, $this->send(static fn($cart, $save, Closure $state) => $state($class))->getStatusCode());
        self::assertStringContainsString($reason, implode($this->errors));
    }

    public function testAPropertyThatOnlyItsClassMayWriteIsRolledBack(): void
    {
        $class = (new class {
            public private(set) string $holder;

            public function take(string $holder): void
            {
                $this->holder = $holder;
            }
        })::class;
        $app = $this->app();
        CartActor::$methods['inner'] = static function (Cart $cart, Closure $save, Closure $state) use ($class): void {
            $state($class)->take('inner');
            throw new \RuntimeException('inner');
        };
        $hasOwner = $this->turn(function (Cart $cart, Closure $save, Closure $state) use ($app, $class): bool {
            $this->nested();

            return isset($state($class)->holder);
        }, $app);

        self::assertFalse($hasOwner);
        self::assertSame([], $this->store);
    }

    public function testAValueWithoutJsonIsRolledBack(): void
    {
        $this->store = ['price' => '"1.50"'];
        $app = $this->app();
        CartActor::$methods['inner'] = static function (Cart $cart): void {
            $cart->price = "\xff";
            throw new \RuntimeException('inner');
        };
        $price = $this->turn(function (Cart $cart) use ($app): string {
            $this->nested();

            return $cart->price;
        }, $app);

        self::assertSame('1.50', $price);
    }

    public function testTwoTasksThatLoadTheStateGetTheSameObject(): void
    {
        $history = (new class {
            public array $history = [];
        })::class;
        $this->turn(static function (Cart $cart, Closure $save, Closure $state) use ($history): void {
            [$one, $two] = Concurrent::all(static fn() => $state($history), static fn() => $state($history));
            self::assertSame($one, $two);
        });
    }

    public function testSavedChangesStayWhenTheCallThrowsLater(): void
    {
        $this->store = ['count' => '1'];
        $app = $this->app(keepActive: true);
        $response = $this->send(static function (Cart $cart, Closure $save): void {
            $cart->count = 2;
            $save();
            $cart->count = 3;
            throw new \RuntimeException('too late');
        }, $app);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['count' => '2'], $this->store);
        self::assertSame(2, $this->turn(static fn(Cart $cart): int => $cart->count, $app));
    }

    public function testAnActorCanGoBackToTheValuesThatWereSavedLast(): void
    {
        $this->store = ['count' => '1', 'items' => '["saved"]'];
        $after = $this->turn(static function (Cart $cart, Closure $save, Closure $state, Closure $rollBack): array {
            $cart->count = 2;
            $save();
            $cart->count = 3;
            $cart->items[] = 'unsaved';
            $rollBack();

            return [$cart->count, $cart->items];
        });

        self::assertSame([2, ['saved']], $after);
        self::assertSame(['count' => '2', 'items' => '["saved"]'], $this->store);
    }

    public function testThePropertiesOfAStateAreReadAtTheSameTime(): void
    {
        $this->turn(static fn(Cart $cart): int => $cart->count);

        self::assertGreaterThan(1, count($this->sidecar->paths));
        self::assertSame(1, $this->sidecar->now, 'as long as one read');
    }

    /** So a class with a large property can be split without touching the stored data. */
    public function testAnActorLoadsOnlyTheStateItAsksForAndSavesAllOfItTogether(): void
    {
        $this->store = ['history' => '["old"]', 'count' => '1'];
        $history = new class {
            public array $history = [];
        };
        $this->turn(static fn(Cart $cart): int => ++$cart->count);
        self::assertNotContains('history', $this->sidecar->requested);
        $this->commits = [];
        $this->turn(static function (Cart $cart, Closure $save, Closure $state) use ($history): void {
            $cart->count++;
            $state($history::class)->history[] = 'new';
        });

        self::assertSame([['upsert', 'count', 3], ['upsert', 'history', ['old', 'new']]], $this->operations());
    }

    /** Each would keep its own value, also when only one of them changes it. */
    public function testTwoStateClassesOfAnActorCannotDeclareTheSameKey(): void
    {
        $response = $this->send(static function (Cart $cart, Closure $save, Closure $state): void {
            $cart->price = '1.00';
            $state((new class {
                public int $count = 0;
            })::class);
        });

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('both declare: count', implode($this->errors));
        self::assertSame([], $this->commits);
    }

    private function app(bool $keepActive = false, ?ObjectFactory $factory = null): DaprAppHandler
    {
        $builder = new DaprAppBuilder();
        if ($factory !== null) {
            $builder->objectFactory($factory);
        }

        $this->client = DaprClient::over($this->sidecar);

        return $this->app = $builder
            ->actors(new ActorConfig(
                ['Cart' => CartActor::class],
                reentrantConfig: new ReentrantConfig(),
                keepActive: $keepActive,
            ))
            ->daprClient($this->client)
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

    private function send(Closure $method, ?DaprAppHandler $app = null): \Psr\Http\Message\ResponseInterface
    {
        CartActor::$methods['outer'] = $method;

        return ($app ?? $this->app())->handle($this->request('outer'));
    }

    private function turn(Closure $method, ?DaprAppHandler $app = null): mixed
    {
        $response = $this->send($method, $app);
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body . implode("\n", $this->errors));

        return $body === '' ? null : json_decode($body, true);
    }

    /** The actor calls itself. Returns the status, so a failure counts as caught. */
    private function nested(): int
    {
        try {
            $this->client->actor->invoke(new ActorReference('1', 'Cart'), 'call', 'inner');

            return 200;
        } catch (\Dapr\Exceptions\DaprException $failure) {
            return (int) $failure->getStatusCode();
        }
    }

    private function request(string $method): ServerRequest
    {
        return new ServerRequest('PUT', '/actors/Cart/1/method/call', ['Dapr-Reentrancy-Id' => 'chain'], json_encode($method));
    }

    /** @return array{0: int, 1: string, 2?: array<string, string>} */
    private function answer(string $path, string $body): array
    {
        if (str_ends_with($path, '/method/call')) {
            $response = $this->app->handle($this->request(json_decode($body)));

            return [$response->getStatusCode(), (string) $response->getBody()];
        }
        if (!str_ends_with($path, '/state')) {
            if (!$this->isReadable) {
                return [500, '{"errorCode":"ERR_BOOM","message":"no"}'];
            }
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
