<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Cache;

use ArrayObject;
use Dapr\Bridge\Symfony\Cache\Internal\DaprCacheItem;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use DateTime;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DaprCacheWireTest extends TestCase
{
    public function testPostedEnvelopesSurviveTheHttpBoundary(): void
    {
        $mock = new MockHandler();
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $state = new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client([
            'handler' => $stack,
            'base_uri' => 'http://localhost',
        ])));
        $pool = new DaprCachePool($state, serializationKey: 'secret');
        foreach ([
            new CachePrivateWireValue(),
            new DateTime('2000-01-01T00:00:00Z'),
            new DateTimeImmutable('2000-01-01T00:00:00Z'),
            null,
            false,
            42,
        ] as $value) {
            $mock->append(new Response(204));
            self::assertTrue($pool->save(new DaprCacheItem('key')->set($value)));
            $request = $history[array_key_last($history)]['request'];
            self::assertSame('POST', $request->getMethod());
            $posted = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('cache:key', $posted[0]['key']);
            $envelope = $posted[0]['value'];
            self::assertSame(1, $envelope['codec']);
            self::assertNull($envelope['expiration']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $envelope['signature']);
            $mock->append(new Response(200, body: json_encode($envelope, JSON_THROW_ON_ERROR)));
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
                $mock->append(new Response(200, body: json_encode($broken, JSON_THROW_ON_ERROR)));
                self::assertFalse($pool->getItem('key')->isHit());
            }
            foreach ([
                [$pool, 'other'],
                [new DaprCachePool($state, 'other', serializationKey: 'secret'), 'key'],
                [new DaprCachePool($state, prefix: 'other:', serializationKey: 'secret'), 'key'],
            ] as [$reader, $key]) {
                $mock->append(new Response(200, body: json_encode($envelope, JSON_THROW_ON_ERROR)));
                self::assertFalse($reader->getItem($key)->isHit());
            }
        }
    }

    public function testInternalContainersAreRejectedWithoutPosting(): void
    {
        $state = new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client([
            'handler' => HandlerStack::create(new MockHandler()),
        ])));
        $container = new ArrayObject();
        $pool = new DaprCachePool($state, serializationKey: 'secret');
        self::assertFalse($pool->save(new DaprCacheItem('key')->set($container)));
    }

    public function testAuthenticatedExpiredAndCorruptEntriesAreMisses(): void
    {
        $mock = new MockHandler();
        $pool = new DaprCachePool(new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client([
            'handler' => HandlerStack::create($mock),
        ]))), serializationKey: 'secret');
        foreach ([
            [serialize('expired'),          946684800],
            ['invalid serialized bytes',       null],
            ['O:17:"MissingWireClassXx":0:{}', null],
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
            $mock->append(new Response(200, body: json_encode($envelope, JSON_THROW_ON_ERROR)));
            self::assertFalse($pool->getItem('key')->isHit());
        }
    }

    public function testLegacyReadIsAMissWhenSerializationKeyIsSet(): void
    {
        // Security over migration: a codec-less entry cannot be authenticated, so it is never a hit once a key is set.
        $mock = new MockHandler([new Response(200, body: '{"value":{"legacy":true},"expiration":null}')]);
        $pool = new DaprCachePool(new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client([
            'handler' => HandlerStack::create($mock),
        ]))), serializationKey: 'secret');

        self::assertFalse($pool->getItem('key')->isHit());
    }

    public function testLegacyReadStillWorksWithoutASerializationKey(): void
    {
        $mock = new MockHandler([new Response(200, body: '{"value":{"legacy":true},"expiration":null}')]);
        $pool = new DaprCachePool(new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client([
            'handler' => HandlerStack::create($mock),
        ]))));

        $item = $pool->getItem('key');
        self::assertTrue($item->isHit());
        self::assertSame(['legacy' => true], $item->get());
    }

    public function testUnsignedCodecLessEntryIsMissWhenSerializationKeyIsSet(): void
    {
        $mock = new MockHandler([
            new Response(200, body: '{"value":{"role":"admin"},"expiration":null}'),
        ]);
        $pool = new DaprCachePool(new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client([
            'handler' => HandlerStack::create($mock),
        ]))), serializationKey: 'secret');
        self::assertFalse($pool->getItem('key')->isHit());
    }

    public function testCodecLessEntryCarryingAWrongSignatureIsMissWhenSerializationKeyIsSet(): void
    {
        $mock = new MockHandler([
            new Response(
                200,
                body: '{"value":{"role":"admin"},"expiration":null,"signature":"' . str_repeat('0', 64) . '"}',
            ),
        ]);
        $pool = new DaprCachePool(new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client([
            'handler' => HandlerStack::create($mock),
        ]))), serializationKey: 'secret');
        self::assertFalse($pool->getItem('key')->isHit());
    }

    public function testDeferredExceptionRetainsFailingAndLaterEntriesForRetry(): void
    {
        $mock = new MockHandler([new Response(204), new Response(500), new Response(204), new Response(204)]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $pool = new DaprCachePool(new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client(['handler' => $stack]))));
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

    public function testUserSerializationHookIsNeverInvoked(): void
    {
        CacheWireHook::$calls = 0;
        $pool = new DaprCachePool(new StateHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client([
            'handler' => HandlerStack::create(new MockHandler()),
        ]))), serializationKey: 'secret');
        self::assertFalse($pool->save(new DaprCacheItem('key')->set(new CacheWireHook())));
        self::assertSame(0, CacheWireHook::$calls);
        self::assertFalse($pool->save(new DaprCacheItem('key')->set(new CacheWireDate())));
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

class CacheWireDate extends DateTimeImmutable {

    public function testAuthenticatedWireRoundtrip(): void
    {
        $wire = null;
        $state = $this->createStub(StateHandler::class);
        $state
            ->method('save')
            ->willReturnCallback(static function (string $store, StateItem $item) use (&$wire): void {
                $wire = json_encode($item->value, JSON_THROW_ON_ERROR);
            });
        $state
            ->method('get')
            ->willReturnCallback(static function () use (&$wire) {
                return new StateItem('key', json_decode($wire, true, flags: JSON_THROW_ON_ERROR));
            });
        $pool = new DaprCachePool($state, serializationKey: 'test-secret');
        foreach ([
            null,
            false,
            42,
            1.25,
            "binary\xff",
            ['nested' => [false, null]],
            new DateTimeImmutable('2025-01-01'),
        ] as $value) {
            self::assertTrue($pool->save(new DaprCacheItem('wire')->set($value)));
            self::assertTrue($pool->getItem('wire')->isHit());
            self::assertEquals($value, $pool->getItem('wire')->get());
        }
        self::assertFalse(
            new DaprCachePool($state)
                ->getItem('wire')
                ->isHit(),
        );
        self::assertFalse(
            new DaprCachePool($state, serializationKey: 'wrong')
                ->getItem('wire')
                ->isHit(),
        );
    }
}
