<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorReference;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\Actors\ActorClass;

class ActorReferenceTest extends DaprTests
{
    public function testGetFromActor(): void
    {
        $actor = new ActorClass(
            'my-id',
            new \Dapr\Tests\Fixtures\Actors\TestActorState(
                $this->getNewActorHandler($this->getHttpClientStack()->client),
                new \Psr\Log\NullLogger(),
            ),
        );
        $reference = ActorReference::get($actor);
        $this->assertEquals(
            new ActorReference('my-id', 'TestActor'),
            $reference,
        );
    }

    public function testSerialization(): void
    {
        $reference = new ActorReference('id', 'TestActor');
        $this->assertSame(
            json_encode(['ActorId' => 'id', 'ActorType' => 'TestActor']),
            json_encode($reference),
        );
    }

    public function testDeserialization(): void
    {
        $reference = new ActorReference('id', 'TestActor');
        $this->assertEquals(
            $reference,
            ActorReference::fromArray(
                json_decode(json_encode(['ActorId' => 'id', 'ActorType' => 'TestActor']), true),
            ),
        );
    }
}
