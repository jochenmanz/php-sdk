<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\TrackingState;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Tests\Mocks\VirtualSidecar;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class TrackedAddress
{
    public string $city = '';
}

final class TrackingCart extends TrackingState
{
    public array $items = [];
    public ?TrackedAddress $address = null;
    public ?DateTimeImmutable $created = null;
    public float $total = 0.0;
    public int $count = 0;
    public ?array $tags = null;
}

/** EXPERIMENT, see "The alternative" in EXPERIMENT.md. */
final class TrackingActorStateTest extends TestCase
{
    /** @var array<string, string> */
    private array $store = [];
    /** @var list<array> */
    private array $commits = [];
    private VirtualSidecar $sidecar;

    public function testInnerChangesAreSavedAndOnlyUsedPropertiesAreRead(): void
    {
        $this->store = ['items' => '["a"]', 'address' => '{"city":"Köln"}', 'total' => '1.50'];
        $state = $this->cart();
        $state->items[] = 'b';
        $state->address->city = 'Bonn';
        $state->saveState();

        self::assertSame(['items', 'address', 'state'], $this->sidecar->requested);
        self::assertSame(['a', 'b'], $this->commits[0][0]['request']['value']);
        self::assertSame('Bonn', $this->commits[0][1]['request']['value']['city']);
        self::assertSame(['a', 'b'], $this->cart()->items);
    }

    public function testReadingWritesNothing(): void
    {
        $this->store = ['items' => '[1.50, 1e2]', 'created' => '"2026-01-01T10:00:00Z"', 'total' => '10'];
        $state = $this->cart();
        self::assertSame([[1.5, 100.0], '2026', 0], [$state->items, $state->created->format('Y'), $state->count]);
        $state->saveState();

        self::assertSame([], $this->commits);
    }

    public function testUnsetDeletesAndRollbackRestores(): void
    {
        $this->store = ['items' => '["a"]', 'count' => '3'];
        $state = $this->cart();
        $state->items[] = 'b';
        unset($state->count);
        self::assertSame(0, $state->count);
        $state->rollBack();
        self::assertSame([['a'], 3], [$state->items, $state->count]);
        unset($state->count);
        $state->saveState();

        self::assertSame([[['operation' => 'delete', 'request' => ['key' => 'count']]]], $this->commits);
    }

    public function testAnInnerWriteDuringAnEarlySaveIsSavedWithTheNextOne(): void
    {
        $state = $this->cart();
        $state->items[] = 'first';
        Concurrent::all($state->saveState(...), static function () use ($state): void {
            $state->items[] = 'late';
        });
        $state->saveState();

        self::assertSame(['["first"]', '["first","late"]'], array_map(
            static fn(array $commit): string => json_encode($commit[0]['request']['value']),
            $this->commits,
        ));
    }

    /** A gap of the alternative: PHP asks `__isset()` first, which does not know the value that was handed out. */
    public function testAnAppendedValueIsNotSeenByTheNullCoalescingOperator(): void
    {
        $state = $this->cart();
        $state->tags[] = 'a';

        self::assertSame(['a'], $state->tags);
        self::assertSame([], $state->tags ?? []);
    }

    /** Another gap: a reference to a property that does not exist is handed out like any other. */
    public function testATypoOverwritesAnotherKey(): void
    {
        $this->store = ['history' => '[1,2,3]'];
        $state = $this->cart();
        $state->history[] = 4;
        $state->saveState();

        self::assertSame('[4]', $this->store['history']);
    }

    private function cart(): TrackingCart
    {
        $this->sidecar = new VirtualSidecar(['state' => 3], answers: function (string $path, string $body): array {
            if (!str_ends_with($path, '/state')) {
                $json = $this->store[basename($path)] ?? null;

                return $json === null ? [204, ''] : [200, $json, ['Content-Type' => 'application/json']];
            }
            $this->commits[] = json_decode($body, true);
            foreach ($this->commits[array_key_last($this->commits)] as ['request' => $request]) {
                $this->store[$request['key']] = json_encode($request['value'] ?? null);
            }

            return [204, ''];
        });
        Scheduler::get()->attach($this->sidecar);
        $reference = new ActorReference('1', 'Cart');
        $state = new TrackingCart(DaprClient::create(transport: $this->sidecar)->actor, new NullLogger());
        $state->init($reference, new MemoryCache($reference, 'cart'));

        return $state;
    }
}
