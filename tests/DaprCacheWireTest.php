<?php

declare(strict_types=1);

use Dapr\Bridge\Symfony\Cache\DaprCacheItem;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\Handlers\StateHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class DaprCacheWireTest extends TestCase
{
    public function testPostedEnvelopesSurviveTheHttpBoundary(): void
    {
        $mock = new MockHandler();
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $state = new StateHandler(new Client([
            'handler' => $stack,
            'base_uri' => 'http://localhost',
        ]), new PromiseHandler());
        $pool = new DaprCachePool($state, serializationKey: 'secret');
        foreach ([new CachePrivateWireValue(), null, false, 42] as $value) {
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
        $state = new StateHandler(new Client([
            'handler' => HandlerStack::create(new MockHandler()),
        ]), new PromiseHandler());
        $container = new ArrayObject();
        $pool = new DaprCachePool($state, serializationKey: 'secret');
        self::assertFalse($pool->save(new DaprCacheItem('key')->set($container)));
    }
}

class CachePrivateWireValue
{
    private string $value = 'private state';
}
