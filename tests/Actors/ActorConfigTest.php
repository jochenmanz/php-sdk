<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ReentrantConfig;
use Dapr\Tests\Fixtures\Actors\ActorClass;
use DateInterval;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ActorConfigTest extends TestCase
{
    /** @return iterable<string, array{array<array-key, mixed>, string}> */
    public static function unusableActors(): iterable
    {
        yield 'list instead of a map' => [[ActorClass::class], 'Actor types are the keys of the map'];
        yield 'no class name' => [['Number' => 123], 'Actor class must be a string'];
        yield 'unknown class' => [['Unknown' => 'NonExistentClass'], "Actor class 'NonExistentClass' does not exist"];
        yield 'interface' => [['Ghost' => GhostActorApi::class], 'is an interface'];
        yield 'class that is no actor' => [['Plain' => PlainNotAnActor::class], 'must extend Dapr\\Actors\\Actor'];
        yield 'abstract class' => [['Abstract' => AbstractOnlyActor::class], 'cannot be instantiated'];
        yield 'remote method named like one of the SDK' => [
            ['Reserved' => ReservedMethodActor::class],
            'reuses an SDK actor method name',
        ];
        yield 'remote method with an optional second parameter' => [
            ['Two' => OptionalArgumentActor::class],
            'declares 2 parameters',
        ];
        yield 'variadic remote method' => [['Variadic' => VariadicArgumentActor::class], 'is variadic'];
    }

    /** @param array<array-key, mixed> $actors */
    #[DataProvider('unusableActors')]
    public function testAnActorThatCouldNotBeCalledIsRefusedAtRegistration(array $actors, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        new ActorConfig($actors);
    }

    public function testDaprReceivesTheConfiguredSettings(): void
    {
        $config = new ActorConfig(
            ['TestActor' => ActorClass::class],
            new DateInterval('PT1S'),
            new DateInterval('PT2S'),
            new DateInterval('PT3S'),
            true,
            reentrantConfig: new ReentrantConfig(12),
            remindersStoragePartitions: 1,
        );

        self::assertEquals(
            [
                'entities' => ['TestActor'],
                'actorIdleTimeout' => '0h0m1s0us',
                'actorScanInterval' => '0h0m2s0us',
                'drainOngoingCallTimeout' => '0h0m3s0us',
                'drainRebalancedActors' => true,
                'reentrancy' => ['enabled' => true, 'maxStackDepth' => 12],
                'remindersStoragePartitions' => 1,
            ],
            json_decode(json_encode($config), true),
        );
    }
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface GhostActorApi
{
    public function ping(): void;
}

class PlainNotAnActor
{
    public function getType(): string
    {
        return 'plain';
    }
}

abstract class AbstractOnlyActor extends \Dapr\Actors\Actor {}

#[\Dapr\Actors\Attributes\ActorInterface]
interface OptionalArgumentApi
{
    public function lookup(string $key, ?string $fallback = null): ?string;
}

final class OptionalArgumentActor extends \Dapr\Actors\Actor implements OptionalArgumentApi
{
    public function getType(): string
    {
        return 'optional-args';
    }

    public function lookup(string $key, ?string $fallback = null): ?string
    {
        return $key;
    }
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface ReservedActorApi
{
    public function onActivation(): void;
}

final class ReservedMethodActor extends \Dapr\Actors\Actor implements ReservedActorApi
{
    public function getType(): string
    {
        return 'reserved';
    }
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface VariadicArgumentApi
{
    public function tag(string ...$tags): void;
}

final class VariadicArgumentActor extends \Dapr\Actors\Actor implements VariadicArgumentApi
{
    public function getType(): string
    {
        return 'variadic';
    }

    public function tag(string ...$tags): void {}
}
