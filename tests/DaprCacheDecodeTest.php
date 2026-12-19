<?php

declare(strict_types=1);

use Dapr\Bridge\Symfony\Cache\DaprCacheItem;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the cache pool accepts from the state store and what it refuses to store: every stored entry is untrusted input.
 */
enum CacheDecodeStage: string
{
    case Ready = 'ready';
}

class DaprCacheDecodeTest extends TestCase
{
    private const string SECRET = 'secret';

    private StateHandler $state;

    protected function setUp(): void
    {
        $this->state = $this->createStub(StateHandler::class);
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedUnauthenticatedEntries(): iterable
    {
        yield 'scalar payload' => ['text'];
        yield 'legacy envelope without value' => [['expiration' => null]];
        yield 'unknown codec' => [['codec' => 2, 'value' => base64_encode(serialize('a')), 'expiration' => null]];
        yield 'codec without value' => [['codec' => 1, 'expiration' => null]];
        yield 'value that is not a string' => [['codec' => 1, 'value' => 7, 'expiration' => null]];
        yield 'value that is not base64' => [['codec' => 1, 'value' => '***', 'expiration' => null]];
        yield 'serialized object without a key' => [
            ['codec' => 1, 'value' => base64_encode(serialize(new stdClass())), 'expiration' => null],
        ];
        yield 'serialized enum without a key' => [
            ['codec' => 1, 'value' => base64_encode(serialize(CacheDecodeStage::Ready)), 'expiration' => null],
        ];
        yield 'serialized enum nested in an array without a key' => [
            ['codec' => 1, 'value' => base64_encode(serialize(['s' => CacheDecodeStage::Ready])), 'expiration' => null],
        ];
    }

    public function testAnExplicitEmptySerializationKeyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DaprCachePool($this->state, serializationKey: '');
    }

    #[DataProvider('malformedUnauthenticatedEntries')]
    public function testMalformedEntryIsAMiss(mixed $stored): void
    {
        $this->state->method('get')->willReturn(new StateItem('key', $stored));

        self::assertFalse(
            new DaprCachePool($this->state)
                ->getItem('key')
                ->isHit(),
        );
    }

    public function testEntryWithoutValidSignatureIsAMiss(): void
    {
        $serialized = serialize('payload');
        $envelope = ['codec' => 1, 'value' => base64_encode($serialized), 'expiration' => null];
        $this->state->method('get')->willReturnOnConsecutiveCalls(
            new StateItem('key', $envelope),
            new StateItem('key', $envelope + ['signature' => 7]),
            new StateItem('key', $envelope + ['signature' => str_repeat('0', 64)]),
            new StateItem('key', $envelope + ['signature' => self::sign($serialized, null)]),
        );
        $pool = new DaprCachePool($this->state, serializationKey: self::SECRET);

        self::assertFalse($pool->getItem('key')->isHit(), 'no signature');
        self::assertFalse($pool->getItem('key')->isHit(), 'signature of the wrong type');
        self::assertFalse($pool->getItem('key')->isHit(), 'wrong signature');
        self::assertSame('payload', $pool->getItem('key')->get());
    }

    public function testSignedEntryWithAnIncompleteClassInsideAnArrayIsAMiss(): void
    {
        $class = 'MissingCacheXyz';
        $serialized = sprintf('a:1:{i:0;O:%d:"%s":0:{}}', strlen($class), $class);
        self::assertInstanceOf(
            __PHP_Incomplete_Class::class,
            unserialize($serialized)[0],
            'the fixture must be well-formed, so only the incomplete class can make it a miss',
        );
        $this->state->method('get')->willReturn(new StateItem('key', self::signedEnvelope($serialized)));

        self::assertFalse(
            new DaprCachePool($this->state, serializationKey: self::SECRET)
                ->getItem('key')
                ->isHit(),
        );
    }

    public function testSignedEntryNestedBeyondTheDepthBoundIsAMiss(): void
    {
        $this->state->method('get')->willReturnOnConsecutiveCalls(
            new StateItem('key', self::signedEnvelope(serialize(self::nested(100)))),
            new StateItem('key', self::signedEnvelope(serialize(self::nested(130)))),
        );
        $pool = new DaprCachePool($this->state, serializationKey: self::SECRET);

        self::assertTrue($pool->getItem('key')->isHit());
        self::assertFalse($pool->getItem('key')->isHit());
    }

    public function testValueNestedBeyondTheDepthBoundIsNotSaved(): void
    {
        $state = $this->createMock(StateHandler::class);
        $state->expects($this->once())->method('save');
        $pool = new DaprCachePool($state, serializationKey: self::SECRET);

        self::assertTrue($pool->save(new DaprCacheItem('shallow')->set(self::nested(100))));
        self::assertFalse($pool->save(new DaprCacheItem('deep')->set(self::nested(130))));
    }

    public function testUnauthenticatedPoolKeepsTextThatLooksLikeAClassRecord(): void
    {
        $text = 'Log says E:3:"abc" and O:8:"stdClass"';
        $stored = null;
        $state = $this->createMock(StateHandler::class);
        $state->expects($this->once())->method('save')->willReturnCallback(
            static function (string $store, StateItem $item) use (&$stored): void {
                $stored = $item->value;
            },
        );
        $state->expects($this->once())->method('get')->willReturnCallback(
            static function (string $store, string $key) use (&$stored): StateItem {
                return new StateItem($key, $stored);
            },
        );
        $pool = new DaprCachePool($state);

        self::assertTrue($pool->save(new DaprCacheItem('text')->set($text)));
        self::assertSame($text, $pool->getItem('text')->get());
    }

    public function testUnauthenticatedPoolRefusesEveryObject(): void
    {
        $state = $this->createMock(StateHandler::class);
        $state->expects($this->never())->method('save');
        $pool = new DaprCachePool($state);

        self::assertFalse($pool->save(new DaprCacheItem('object')->set(new stdClass())));
        self::assertFalse($pool->save(new DaprCacheItem('nested')->set(['inner' => new DateTimeImmutable()])));
        self::assertFalse($pool->save(new DaprCacheItem('enum')->set(CacheDecodeStage::Ready)));
    }

    /** @return array<mixed> */
    private static function nested(int $depth): array
    {
        $value = ['leaf'];
        for ($level = 1; $level < $depth; ++$level) {
            $value = [$value];
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private static function signedEnvelope(string $serialized): array
    {
        return [
            'codec' => 1,
            'value' => base64_encode($serialized),
            'expiration' => null,
            'signature' => self::sign($serialized, null),
        ];
    }

    private static function sign(string $serialized, ?int $expiration): string
    {
        return hash_hmac('sha256', serialize(['statestore', 'cache:', 'key', $expiration, $serialized]), self::SECRET);
    }
}
