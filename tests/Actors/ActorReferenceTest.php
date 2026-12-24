<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorReference;
use PHPUnit\Framework\TestCase;

class ActorReferenceTest extends TestCase
{
    /** The format that the Dapr SDKs share, so an actor can be passed to an app in another language. */
    public function testAReferenceTravelsAsJson(): void
    {
        $reference = new ActorReference('id', 'TestActor');
        $json = json_encode($reference);

        self::assertSame('{"ActorId":"id","ActorType":"TestActor"}', $json);
        self::assertEquals($reference, ActorReference::fromArray(json_decode($json, true)));
    }
}
