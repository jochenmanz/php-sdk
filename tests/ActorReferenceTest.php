<?php

use Dapr\Actors\ActorReference;
use Fixtures\ActorClass;

require_once __DIR__ . '/DaprTests.php';

class ActorReferenceTest extends DaprTests
{
    public function testGetFromActor(): void
    {
        $actor = new ActorClass(
            'my-id',
            new \Fixtures\TestActorState(
                $this->createStub(\Dapr\Client\Handlers\ActorHandler::class),
                new \Psr\Log\NullLogger(),
            ),
        );
        $reference = ActorReference::get($actor);
        $this->assertEquals(
            new ActorReference('my-id', 'TestActor'),
            $reference,
        );
    }

    public function testGetRequiresIActor(): void
    {
        $this->expectException(\LogicException::class);
        ActorReference::get(new \stdClass());
    }

    public function testGetRequiresId(): void
    {
        $actor = $this->createStub(\Dapr\Actors\Actor::class);
        $actor->method('getId')->willReturn(null);
        $this->expectException(\LogicException::class);
        ActorReference::get($actor);
    }

    public function testGetters(): void
    {
        $reference = new ActorReference('id', 'TestActor');
        $this->assertSame('id', $reference->getActorId());
        $this->assertSame('TestActor', $reference->getActorType());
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
