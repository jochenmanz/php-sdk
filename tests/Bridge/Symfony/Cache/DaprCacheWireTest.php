<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Cache;

use ArrayObject;
use Dapr\Tests\Mocks\MockTransport;
use Dapr\Bridge\Symfony\Cache\Internal\DaprCacheItem;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Dapr\Testing\FakeSidecar;
use DateTime;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DaprCacheWireTest extends TestCase
{
    public function testPostedEnvelopesSurviveTheHttpBoundary(): void
    {
        $transport = new MockTransport();
        $history = &$transport->history;
        $state = new StateHandler($transport);
        $pool = new DaprCachePool($state, serializationKey: 'secret');
        foreach ([
            new CachePrivateWireValue(),
            new DateTime('2000-01-01T00:00:00Z'),
            new DateTimeImmutable('2000-01-01T00:00:00Z'),
            null,
            false,
            42,
            "binary\xff",
            ['nested' => [false, null]],
        ] as $value) {
            $transport->append(new Response(204));
            self::assertTrue($pool->save(new DaprCacheItem('key')->set($value)));
            $request = $history[array_key_last($history)]['request'];
            self::assertSame('POST', $request->getMethod());
            $posted = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('cache:key', $posted[0]['key']);
            $envelope = $posted[0]['value'];
            self::assertSame(1, $envelope['codec']);
            self::assertNull($envelope['expiration']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $envelope['signature']);
            $transport->append(new Response(200, body: json_encode($envelope, JSON_THROW_ON_ERROR)));
            $item = $pool->getItem('key');
            self::assertTrue($item->isHit());
            self::assertEquals($value, $item->get());
            foreach (['value', 'expiration', 'codec'] as $field) {
                $broken = $envelope;
                $broken[$field] = match ($field) {
                    'value' => base64_encode('s:7:"changed";'),
                    'expiration' => 1,
                    default => 99,
                };
                $transport->append(new Response(200, body: json_encode($broken, JSON_THROW_ON_ERROR)));
                self::assertFalse($pool->getItem('key')->isHit());
            }
            foreach ([
                [$pool, 'other'],
                [new DaprCachePool($state, serializationKey: 'wrong'), 'key'],
                [new DaprCachePool($state, 'other', serializationKey: 'secret'), 'key'],
                [new DaprCachePool($state, prefix: 'other:', serializationKey: 'secret'), 'key'],
            ] as [$reader, $key]) {
                $transport->append(new Response(200, body: json_encode($envelope, JSON_THROW_ON_ERROR)));
                self::assertFalse($reader->getItem($key)->isHit());
            }
        }
    }

    public function testAuthenticatedExpiredAndCorruptEntriesAreMisses(): void
    {
        $transport = new MockTransport();
        $pool = new DaprCachePool(new StateHandler($transport), serializationKey: 'secret');
        foreach ([
            [serialize('expired'),          946684800],
            ['invalid serialized bytes',       null],
            ['a:1:{i:0;O:18:"MissingWireClassXx":0:{}}', null],
        ] as [$bytes, $expiration]) {
            $envelope = [
                'codec' => 1,
                'value' => base64_encode($bytes),
                'expiration' => $expiration,
                'signature' => hash_hmac(
                    'sha256',
                    serialize(['statestore', 'cache:', 'key', $expiration, $bytes]),
                    'secret',
                ),
            ];
            $transport->append(new Response(200, body: json_encode($envelope, JSON_THROW_ON_ERROR)));
            self::assertFalse($pool->getItem('key')->isHit());
        }
    }

    /** Nobody can tell who has written an entry of version 1, so a pool with a key does not trust it. */
    public function testAnEntryOfVersion1IsReadOnlyWithoutASerializationKey(): void
    {
        $entry = ['value' => ['role' => 'admin'], 'expiration' => null];
        $state = new FakeSidecar()->client()->state;
        $state->save('statestore', new StateItem('cache:key', $entry), new StateItem('cache:signed', $entry + ['signature' => str_repeat('0', 64)]));

        self::assertSame(['role' => 'admin'], new DaprCachePool($state)->getItem('key')->get());
        $pool = new DaprCachePool($state, serializationKey: 'secret');
        self::assertFalse($pool->getItem('key')->isHit());
        self::assertFalse($pool->getItem('signed')->isHit());
    }

    public function testDeferredExceptionRetainsFailingAndLaterEntriesForRetry(): void
    {
        $transport = new MockTransport([new Response(204), new Response(500), new Response(204), new Response(204)]);
        $history = &$transport->history;
        $pool = new DaprCachePool(new StateHandler($transport));
        foreach (['first', 'failing', 'later'] as $key) {
            self::assertTrue($pool->saveDeferred(new DaprCacheItem($key)->set($key)));
        }
        try {
            $pool->commit();
            self::fail('Expected the state save to throw');
        } catch (\Dapr\Exceptions\DaprException) {
            self::assertCount(2, $history);
        }
        self::assertTrue($pool->commit());
        self::assertTrue($pool->commit());
        self::assertSame(
            ['cache:first', 'cache:failing', 'cache:failing', 'cache:later'],
            array_map(
                static fn(array $entry): string => json_decode(
                    (string) $entry['request']->getBody(),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                )[0]['key'],
                $history,
            ),
        );
    }

    public function testAValueThatCannotBeStoredSafelyIsRefusedAndItsHooksDoNotRun(): void
    {
        CacheWireHook::$calls = 0;
        $pool = new DaprCachePool(new StateHandler(new MockTransport()), serializationKey: 'secret');

        // An ArrayObject could hide a value from the check, and the check of a huge structure would take too long
        foreach ([new CacheWireHook(), new CacheWireDate(), new ArrayObject(), array_fill(0, 100_000, [])] as $value) {
            self::assertFalse($pool->save(new DaprCacheItem('key')->set($value)));
        }
        self::assertSame(0, CacheWireHook::$calls);
    }
}

class CachePrivateWireValue
{
    private string $value = 'private state';
}

class CacheWireHook
{
    public static int $calls = 0;

    public function __serialize(): array
    {
        self::$calls++;
        throw new RuntimeException('Serialization hooks must not run');
    }
}

class CacheWireDate extends DateTimeImmutable {}
