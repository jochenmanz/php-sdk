<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorConfig;
use Dapr\Tests\DaprTests;
use DateInterval;
use Dapr\Tests\Fixtures\Actors\ActorClass;
use InvalidArgumentException;

// @mago-expect lint:too-many-methods — one test per registration rule; each is a separate failure mode
class ActorConfigTest extends DaprTests
{
    public function testAListOfClassesHasNoActorTypes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Actor types are the keys of the map');

        new ActorConfig([ActorClass::class]);
    }

    public function testActorClassCanBeRegisteredUnderTwoAliases(): void
    {
        $config = new ActorConfig(['first' => ActorClass::class, 'second' => ActorClass::class]);

        $this->assertSame(ActorClass::class, $config->getActorClass('first'));
        $this->assertSame(ActorClass::class, $config->getActorClass('second'));
        $this->assertNotEmpty($config->getStateTypes(ActorClass::class));
    }

    public function testDuplicateStateTypesAreRejectedBeforeActivation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('injects state type');
        new ActorConfig(['duplicate' => DuplicateStateActor::class]);
    }

    public function testRemoteInterfaceCannotDeclareAnSdkLifecycleMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reuses an SDK actor method name');
        new ActorConfig(['reserved' => ReservedMethodActor::class]);
    }

    public function testInterfaceIsRejectedAsAnActorClass(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Actor class '" . GhostActorApi::class . "' is an interface");
        new ActorConfig(['Ghost' => GhostActorApi::class]);
    }

    public function testClassThatDoesNotImplementActorIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Actor class '" . PlainNotAnActor::class . "' must implement Dapr\\Actors\\Actor");
        new ActorConfig(['Plain' => PlainNotAnActor::class]);
    }

    public function testAbstractActorIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Actor class '" . AbstractOnlyActor::class . "' cannot be instantiated");
        new ActorConfig(['Abstract' => AbstractOnlyActor::class]);
    }

    public function testRemoteMethodWithTwoRequiredParametersIsRejectedAtRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('declares 2 parameters, but actor methods accept at most one argument');
        new ActorConfig(['TwoArgs' => TwoArgumentActor::class]);
    }

    public function testRemoteMethodWithOptionalSecondParameterIsRejectedAtRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('declares 2 parameters, but actor methods accept at most one argument');
        new ActorConfig(['OptionalArg' => OptionalArgumentActor::class]);
    }

    public function testVariadicRemoteMethodIsRejectedAtRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is variadic, but actor methods accept at most one argument');
        new ActorConfig(['Variadic' => VariadicArgumentActor::class]);
    }

    public function testSerialization(): void
    {
        $config = new ActorConfig(
            ['TestActor' => ActorClass::class],
            new DateInterval('PT1S'),
            new DateInterval('PT2S'),
            new DateInterval('PT3S'),
            true,
        );
        $this->assertSame(
            [
                'entities' => ['TestActor'],
                'actorIdleTimeout' => '0h0m1s0us',
                'actorScanInterval' => '0h0m2s0us',
                'drainOngoingCallTimeout' => '0h0m3s0us',
                'drainRebalancedActors' => true,
            ],
            json_decode(json_encode($config), true),
        );
    }

    public function testReentrancy(): void
    {
        $config = new ActorConfig(
            ['TestActor' => ActorClass::class],
            reentrantConfig: new \Dapr\Actors\ReentrantConfig(12),
            remindersStoragePartitions: 1,
        );
        $this->assertSame(
            [
                'entities' => ['TestActor'],
                'reentrancy' => [
                    'enabled' => true,
                    'maxStackDepth' => 12,
                ],
                'remindersStoragePartitions' => 1,
            ],
            json_decode(json_encode($config), true),
        );
    }

    public function testInvalidActorClassType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Actor class must be a string');
        new ActorConfig(['TestActor' => 123]);
    }

    public function testNonExistentActorClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Actor class 'NonExistentClass' does not exist");
        new ActorConfig(['TestActor' => 'NonExistentClass']);
    }

    public function testRemindersStoragePartitionsValidation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Reminders storage partitions must be >= 1');
        new ActorConfig(remindersStoragePartitions: 0);
    }

    public function testNonExistentCacheClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cache class 'NonExistentCache' does not exist");
        new ActorConfig(cacheClass: 'NonExistentCache');
    }
}

class DuplicateStateActor extends \Dapr\Actors\AbstractActor
{
    public function __construct(
        public \Dapr\Tests\Fixtures\Actors\TestActorState $first,
        public \Dapr\Tests\Fixtures\Actors\TestActorState $second,
    ) {}

    public function getType(): string
    {
        return 'duplicate';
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

abstract class AbstractOnlyActor extends \Dapr\Actors\AbstractActor {}

#[\Dapr\Actors\Attributes\ActorInterface]
interface TwoArgumentApi
{
    public function transfer(string $from, string $to): void;
}

final class TwoArgumentActor extends \Dapr\Actors\AbstractActor implements TwoArgumentApi
{
    public function getType(): string
    {
        return 'two-args';
    }

    public function transfer(string $from, string $to): void {}
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface OptionalArgumentApi
{
    public function lookup(string $key, ?string $fallback = null): ?string;
}

final class OptionalArgumentActor extends \Dapr\Actors\AbstractActor implements OptionalArgumentApi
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

final class ReservedMethodActor extends \Dapr\Actors\AbstractActor implements ReservedActorApi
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

final class VariadicArgumentActor extends \Dapr\Actors\AbstractActor implements VariadicArgumentApi
{
    public function getType(): string
    {
        return 'variadic';
    }

    public function tag(string ...$tags): void {}

    public function testReentrantActorsCannotShareStateFiles(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Reentrant actors cannot use');

        new ActorConfig(reentrantConfig: new \Dapr\Actors\ReentrantConfig(), cacheClass: \Dapr\Actors\Cache\FileCache::class);
    }
}
