<?php

use Dapr\Actors\ActorConfig;
use Fixtures\ActorClass;

require_once __DIR__ . '/DaprTests.php';

class ActorConfigTest extends DaprTests
{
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
}
