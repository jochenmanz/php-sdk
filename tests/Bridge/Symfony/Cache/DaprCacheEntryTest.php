<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Cache;

use ArrayObject;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Dapr\Testing\FakeSidecar;
use DateTime;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

enum CacheStage: string
{
    case Ready = 'ready';
}

/** What the pool stores, and which stored entries it trusts. */
final class DaprCacheEntryTest extends TestCase
{
    private const string SECRET = 'secret';

    private StateHandler $state;

    #[\Override]
    protected function setUp(): void
    {
        $this->state = new FakeSidecar()->client()->state;
        // The version that is part of every key until somebody clears the pool
        foreach ([['statestore', 'cache:'], ['statestore', 'other:'], ['second', 'cache:']] as [$store, $prefix]) {
            $this->state->save($store, new StateItem("{$prefix}:", self::entry(serialize('v1:'), null, ':', $store, $prefix)));
        }
    }

    private function pool(?string $key = null): DaprCachePool
    {
        return new DaprCachePool($this->state, serializationKey: $key);
    }

    private function store(mixed $entry): void
    {
        $this->state->save('statestore', new StateItem('cache:v1:key', $entry));
    }

    /** @return array{codec: int, value: string, expiration: int|null, signature: string} */
    private static function entry(
        string $bytes,
        ?int $expiration = null,
        string $key = 'v1:key',
        string $store = 'statestore',
        string $prefix = 'cache:',
    ): array
    {
        return [
            'codec' => 1,
            'value' => base64_encode($bytes),
            'expiration' => $expiration,
            'signature' => hash_hmac('sha256', serialize([$store, $prefix, $key, $expiration, $bytes]), self::SECRET),
        ];
    }

    /** @return iterable<string, array{mixed}> */
    public static function data(): iterable
    {
        yield 'null' => [null];
        yield 'false' => [false];
        yield 'bytes that are not UTF-8' => ["binary\xff"];
        yield 'nested' => [['nested' => [false, null]]];
        yield 'text like a serialized object' => ['Log says E:3:"abc" and O:8:"stdClass"'];
        yield 'a long list' => [range(1, 20_000)];
    }

    #[DataProvider('data')]
    public function testDataIsReadAsItWasSaved(mixed $value): void
    {
        self::assertTrue($this->pool()->save($this->pool()->getItem('key')->set($value)));

        $item = $this->pool()->getItem('key');
        self::assertTrue($item->isHit());
        self::assertSame($value, $item->get());
    }

    public function testObjectsAreReadWithTheKeyThatSignedThem(): void
    {
        $shared = new stdClass();
        $shared->self = $shared;
        for ($i = 0; $i < 30; ++$i) {
            $shared = (object) ['left' => $shared, 'right' => $shared];
        }
        $value = [new CachePrivateValue(), new DateTime('2000-01-01'), new DateTimeImmutable('2000-01-01'), CacheStage::Ready, $shared];
        self::assertTrue($this->pool(self::SECRET)->save($this->pool(self::SECRET)->getItem('key')->set($value)->expiresAfter(60)));

        self::assertEquals($value, $this->pool(self::SECRET)->getItem('key')->get());
        self::assertFalse($this->pool('wrong')->getItem('key')->isHit());
        self::assertFalse($this->pool()->getItem('key')->isHit());
    }

    /** @return iterable<string, array{mixed}> */
    public static function entriesWithoutAKey(): iterable
    {
        yield 'scalar payload' => ['text'];
        yield 'without value' => [['expiration' => null]];
        yield 'expiration is text' => [['value' => 'stale', 'expiration' => '1']];
        yield 'expired' => [self::entry(serialize('a'), 946684800)];
        yield 'without a codec' => [['value' => 'a', 'expiration' => null]];
        yield 'unknown codec' => [['codec' => 2] + self::entry(serialize('a'))];
        yield 'invalid base64' => [['value' => '***'] + self::entry('')];
        yield 'object' => [self::entry(serialize(new CacheHook()))];
        yield 'object in the wrapper of Symfony' => [
            self::entry("O:1:\"\xA9\":1:{s:6:\"\x00\x00\x00\x00\x00\x00\";" . serialize(new CacheHook()) . '}'),
        ];
        yield 'enum as a tag in the wrapper of Symfony' => [
            self::entry("O:1:\"\xA9\":2:{s:6:\"\x00\x00\x00\x00\x80\x00\";i:5;i:0;" . serialize(CacheStage::Ready) . '}'),
        ];
        yield 'broken wrapper of Symfony' => [self::entry("O:1:\"\xA9\":0:{}")];
        yield 'nested enum' => [self::entry(serialize(['stage' => CacheStage::Ready]))];
    }

    #[DataProvider('entriesWithoutAKey')]
    public function testAMalformedOrUntrustedEntryIsAMiss(mixed $entry): void
    {
        CacheHook::$calls = 0;
        $this->store($entry);

        self::assertFalse($this->pool()->getItem('key')->isHit());
        self::assertSame(0, CacheHook::$calls);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function entriesWithAKey(): iterable
    {
        $entry = self::entry(serialize('payload'));
        yield 'no signature' => [array_diff_key($entry, ['signature' => true])];
        yield 'signature is a number' => [['signature' => 7] + $entry];
        yield 'wrong signature' => [['signature' => str_repeat('0', 64)] + $entry];
        yield 'changed value' => [['value' => base64_encode(serialize('changed'))] + $entry];
        yield 'changed expiration' => [['expiration' => 4102444800] + $entry];
        yield 'expired' => [self::entry(serialize('payload'), 946684800)];
        yield 'signed, but not readable' => [self::entry('invalid serialized bytes')];
        yield 'signed, but of an unknown class' => [self::entry('a:1:{i:0;O:18:"MissingWireClassXx":0:{}}')];
    }

    /** @param array<string, mixed> $entry */
    #[DataProvider('entriesWithAKey')]
    public function testAnEntryThatTheKeyDidNotSignIsAMiss(array $entry): void
    {
        $this->store(self::entry(serialize('payload')));
        self::assertSame('payload', $this->pool(self::SECRET)->getItem('key')->get());

        $this->store($entry);
        self::assertFalse($this->pool(self::SECRET)->getItem('key')->isHit());
    }

    /** An entry must not be accepted in the place of another one. */
    public function testASignatureHoldsForOneKeyOfOnePool(): void
    {
        $entry = self::entry(serialize('payload'));
        $this->state->save('statestore', new StateItem('cache:v1:other', $entry), new StateItem('other:v1:key', $entry));
        $this->state->save('second', new StateItem('cache:v1:key', $entry));

        self::assertFalse($this->pool(self::SECRET)->getItem('other')->isHit());
        self::assertFalse(new DaprCachePool($this->state, prefix: 'other:', serializationKey: self::SECRET)->getItem('key')->isHit());
        self::assertFalse(new DaprCachePool($this->state, 'second', serializationKey: self::SECRET)->getItem('key')->isHit());
    }

    /** @return iterable<string, array{?string, mixed}> */
    public static function refusedValues(): iterable
    {
        yield 'object without a key' => [null, new stdClass()];
        yield 'nested object without a key' => [null, ['inner' => new DateTimeImmutable()]];
        yield 'enum without a key' => [null, CacheStage::Ready];
        yield 'class with hooks' => [self::SECRET, new CacheHook()];
        yield 'class that extends a date' => [self::SECRET, new CacheDate()];
        yield 'container that can hide values' => [self::SECRET, new ArrayObject()];
        yield 'too many arrays' => [self::SECRET, array_fill(0, 100_000, [])];
        yield 'nested too deep' => [self::SECRET, array_reduce(range(1, 130), static fn(array $inner): array => [$inner], [])];
    }

    #[DataProvider('refusedValues')]
    public function testAValueThatCannotBeStoredSafelyIsRefusedAndItsHooksDoNotRun(?string $key, mixed $value): void
    {
        CacheHook::$calls = 0;
        $pool = $this->pool($key);

        self::assertFalse($pool->save($pool->getItem('key')->set($value)->expiresAfter(60)));
        self::assertFalse($pool->getItem('key')->isHit());
        self::assertSame(0, CacheHook::$calls);
    }

    public function testAnEmptySerializationKeyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->pool('');
    }
}

class CachePrivateValue
{
    private string $value = 'private state';
}

class CacheHook
{
    public static int $calls = 0;

    public function __serialize(): array
    {
        self::$calls++;

        return [];
    }

    public function __unserialize(array $data): void
    {
        self::$calls++;
        throw new RuntimeException('Hooks must not run');
    }
}

class CacheDate extends DateTimeImmutable {}
