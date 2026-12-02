<?php

use Dapr\Actors\ActorConfig;
use Fixtures\ActorClass;

require_once __DIR__ . '/DaprTests.php';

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

class DuplicateStateActor
{
    public function __construct(
        public \Fixtures\TestActorState $first,
        public \Fixtures\TestActorState $second,
    ) {}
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
