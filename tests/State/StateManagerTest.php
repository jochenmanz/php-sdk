<?php

declare(strict_types=1);

namespace Dapr\Tests\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateManager;
use Dapr\Tests\Fixtures\TestObj;
use Dapr\Tests\Mocks\MockTransport;
use Dapr\Tests\Mocks\VirtualSidecar;
use GuzzleHttp\Psr7\Response;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[StateStore('store', Consistency::EventualLastWrite)]
class StoredCart
{
    public static string $shared = 'global';
    public int $count = 0;
    public ?string $note = 'none';
}

final class StoredGiftCart extends StoredCart
{
    public array $items = [];
    public ?TestObj $wrapping = null;
    public string $greeting = 'hello';
}

#[StateStore('store')]
final class StoredPrices
{
    public array $prices = [];
    public int $total {
        get => array_sum($this->prices);
    }
}

final class StateManagerTest extends TestCase
{
    private MockTransport $sidecar;
    private StateManager $manager;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new MockTransport();
        $this->manager = new StateManager(new StateHandler($this->sidecar));
    }

    public function testAnObjectIsLoadedFromItsKeysAndSavedWithTheirEtags(): void
    {
        $this->sidecar->append(new Response(200, body: json_encode([
            ['key' => 'my-shared', 'data' => 'remote'],
            ['key' => 'my-greeting'],
            ['key' => 'my-count', 'data' => 42, 'etag' => 7],
            ['key' => 'my-note', 'data' => null, 'etag' => 'n'],
            ['key' => 'my-items', 'data' => [1, 'two'], 'etag' => 'i'],
            ['key' => 'my-wrapping', 'data' => ['foo' => 'bar'], 'etag' => 'w'],
            ['key' => 'other', 'error' => 'nobody asked for it'],
        ])), new Response(204));
        $cart = new StoredGiftCart();

        $this->manager->loadObject($cart, 'my-', parallelism: 12, metadata: ['zone' => 'west', 'fresh' => true]);

        $load = $this->sidecar->history[0]['request'];
        self::assertSame('POST /v1.0/state/store/bulk?metadata.zone=west&metadata.fresh=true', "{$load->getMethod()} {$load->getUri()}");
        self::assertSame(
            ['keys' => ['my-items', 'my-wrapping', 'my-greeting', 'my-count', 'my-note'], 'parallelism' => 12],
            json_decode((string) $load->getBody(), true),
        );
        self::assertSame([42, null, [1, 'two'], 'hello'], [$cart->count, $cart->note, $cart->items, $cart->greeting]);
        self::assertInstanceOf(TestObj::class, $cart->wrapping);
        self::assertSame('bar', $cart->wrapping->foo);
        self::assertSame('global', StoredCart::$shared);

        $this->manager->saveObject($cart, 'my-');

        $save = $this->sidecar->history[1]['request'];
        self::assertSame('POST /v1.0/state/store', "{$save->getMethod()} {$save->getUri()}");
        $firstWrite = ['consistency' => 'eventual', 'concurrency' => 'first-write'];
        self::assertSame([
            ['key' => 'my-items', 'value' => [1, 'two'], 'etag' => 'i', 'options' => $firstWrite],
            ['key' => 'my-wrapping', 'value' => ['foo' => 'bar'], 'etag' => 'w', 'options' => $firstWrite],
            ['key' => 'my-greeting', 'value' => 'hello', 'options' => ['consistency' => 'eventual', 'concurrency' => 'last-write']],
            ['key' => 'my-count', 'value' => 42, 'etag' => '7', 'options' => $firstWrite],
            ['key' => 'my-note', 'value' => null, 'etag' => 'n', 'options' => $firstWrite],
        ], $this->saved());
    }

    public function testTheOptionsOfASaveApplyToEveryKey(): void
    {
        $this->sidecar->append(new Response(204));

        $this->manager->saveObject(new StoredCart(), metadata: ['ttlInSeconds' => 60], consistency: Consistency::StrongFirstWrite);

        $options = ['options' => ['consistency' => 'strong', 'concurrency' => 'first-write'], 'metadata' => ['ttlInSeconds' => '60']];
        self::assertSame([
            ['key' => 'count', 'value' => 0, ...$options],
            ['key' => 'note', 'value' => 'none', ...$options],
        ], $this->saved());
    }

    public function testAnEventualFirstWriteStaysOneWithAnEtag(): void
    {
        $this->sidecar->append($this->loaded('7'), new Response(204));
        $cart = new StoredCart();
        $this->manager->loadObject($cart);

        $this->manager->saveObject($cart, consistency: Consistency::EventualFirstWrite);

        self::assertSame(['consistency' => 'eventual', 'concurrency' => 'first-write'], $this->saved()[0]['options']);
        self::assertSame('7', $this->saved()[0]['etag']);
    }

    public function testAnObjectWithoutAStoreIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('StateStore attribute');

        $this->manager->loadObject(new class {
            public $never;
        });
    }

    public function testAFailedLoadKeepsTheValuesAndTheirEtags(): void
    {
        $this->sidecar->append(
            $this->loaded('old'),
            new Response(200, body: '[{"key":"count","data":2,"etag":"new"},{"key":"note","error":"unavailable"}]'),
            new Response(204),
        );
        $cart = new StoredCart();
        $this->manager->loadObject($cart);

        try {
            $this->manager->loadObject($cart);
            self::fail('One key could not be read');
        } catch (DaprException $error) {
            self::assertStringContainsString('unavailable', $error->getMessage());
        }

        self::assertSame(1, $cart->count);
        $this->manager->saveObject($cart);
        self::assertSame('old', $this->saved()[0]['etag']);
    }

    public function testAnEtagIsOnlySentForTheKeyItWasLoadedFrom(): void
    {
        $this->sidecar->append($this->loaded('e', 'source-count'), new Response(204), new Response(204));
        $cart = new StoredCart();
        $this->manager->loadObject($cart, 'source-');

        $this->manager->saveObject($cart, 'copy-');
        self::assertSame('copy-count', $this->saved()[0]['key']);
        self::assertArrayNotHasKey('etag', $this->saved()[0]);

        $this->manager->saveObject($cart, 'source-');
        self::assertSame('e', $this->saved()[0]['etag']);
    }

    #[TestWith([null])]
    #[TestWith([Consistency::StrongFirstWrite])]
    public function testASecondSaveIsRefusedUntilTheObjectIsLoadedAgain(?Consistency $consistency): void
    {
        $this->sidecar->append($this->loaded('1'), new Response(204), $this->loaded('2'), new Response(204));
        $cart = new StoredCart();
        $this->manager->loadObject($cart);
        $this->manager->saveObject($cart, consistency: $consistency);

        try {
            $this->manager->saveObject($cart, consistency: $consistency);
            self::fail('The first save has used the ETag');
        } catch (IllegalStateTransition $stale) {
            self::assertStringContainsString('loadObject()', $stale->getMessage());
        }
        self::assertCount(2, $this->sidecar->history, 'The second save must not reach the sidecar');

        $this->manager->loadObject($cart);
        $this->manager->saveObject($cart, consistency: $consistency);
        self::assertSame('2', $this->saved()[0]['etag']);
    }

    public function testAFailedSaveCanBeRepeatedWithTheSameEtag(): void
    {
        $this->sidecar->append($this->loaded('1'), new Response(500), new Response(204));
        $cart = new StoredCart();
        $this->manager->loadObject($cart);

        try {
            $this->manager->saveObject($cart);
            self::fail('The sidecar has rejected the save');
        } catch (DaprException) {
        }
        $this->manager->saveObject($cart);

        self::assertCount(3, $this->sidecar->history);
        self::assertSame('1', $this->saved()[0]['etag']);
    }

    public function testAnExplicitLastWriteSendsNoEtags(): void
    {
        $this->sidecar->append($this->loaded('1'), new Response(204), new Response(204));
        $cart = new StoredCart();
        $this->manager->loadObject($cart);

        foreach ([2, 3] as $requests) {
            $this->manager->saveObject($cart, consistency: Consistency::StrongLastWrite);

            self::assertCount($requests, $this->sidecar->history);
            self::assertArrayNotHasKey('etag', $this->saved()[0]);
            self::assertSame('last-write', $this->saved()[0]['options']['concurrency']);
        }
    }

    #[TestWith(['[]'])]
    #[TestWith(['[{"key":"count","data":1,"etag":""}]'])]
    public function testAnObjectLoadedWithoutEtagsCanBeSavedRepeatedly(string $loaded): void
    {
        $this->sidecar->append(new Response(200, body: $loaded), new Response(204), new Response(204));
        $cart = new StoredCart();
        $this->manager->loadObject($cart);

        $this->manager->saveObject($cart);
        $this->manager->saveObject($cart);

        self::assertCount(3, $this->sidecar->history);
    }

    public function testAnOlderSaveDoesNotSpendTheEtagsOfAFresherLoad(): void
    {
        $sidecar = new VirtualSidecar(['store' => 5, 'bulk' => 1]);
        Scheduler::get()->attach($sidecar);
        $manager = new StateManager(new StateHandler($sidecar));
        $cart = new StoredCart();
        $manager->loadObject($cart);

        Concurrent::all(static fn() => $manager->saveObject($cart), static fn() => $manager->loadObject($cart));
        $manager->saveObject($cart);

        self::assertStringContainsString('"etag":"e-count"', array_last($sidecar->bodies));
    }

    public function testAStateItemWithANewValueIsSavedLikeTheOldOne(): void
    {
        $this->sidecar->append(new Response(200, ['Etag' => '5'], '1'), new Response(204));
        $state = new StateHandler($this->sidecar);

        $item = $state->get('store', 'a', consistency: Consistency::StrongFirstWrite, metadata: ['ttlInSeconds' => 60]);
        $state->save('store', $item->withValue(2));

        self::assertSame(1, $item->value);
        self::assertSame([[
            'key' => 'a',
            'value' => 2,
            'etag' => '5',
            'options' => ['consistency' => 'strong', 'concurrency' => 'first-write'],
            'metadata' => ['ttlInSeconds' => '60'],
        ]], $this->saved());
    }

    public function testAComputedPropertyIsNoKey(): void
    {
        $this->sidecar->append(
            new Response(200, body: '[{"key":"prices","data":[1,2]},{"key":"total","data":99}]'),
            new Response(204),
        );
        $prices = new StoredPrices();

        $this->manager->loadObject($prices);
        $this->manager->saveObject($prices);

        self::assertSame(3, $prices->total);
        self::assertSame(['prices'], array_column($this->saved(), 'key'));
    }

    /** Version 1 stored numbers and booleans as text. */
    public function testValuesAreConvertedToTheTypesOfTheirPropertiesOrNoneIsLoaded(): void
    {
        $this->sidecar->append(
            new Response(200, body: '[{"key":"count","data":"42"},{"key":"note","data":7}]'),
            new Response(200, body: '[{"key":"count","data":"43"},{"key":"note","data":["no text"]}]'),
        );
        $cart = new StoredCart();

        $this->manager->loadObject($cart);
        self::assertSame([42, '7'], [$cart->count, $cart->note]);

        try {
            $this->manager->loadObject($cart);
            self::fail('A list does not fit a string');
        } catch (\TypeError) {
            self::assertSame([42, '7'], [$cart->count, $cart->note]);
        }
    }

    private function loaded(string $etag, string $key = 'count'): Response
    {
        return new Response(200, body: json_encode([['key' => $key, 'data' => 1, 'etag' => $etag]]));
    }

    /** @return list<array<string, mixed>> the items of the last request */
    private function saved(): array
    {
        return json_decode((string) $this->sidecar->lastRequest()?->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
