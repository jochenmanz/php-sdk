<?php

use Dapr\Actors\ActorAddress;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Generators\ProxyFactory;
use Dapr\Deserialization\IDeserializer;
use Dapr\Serialization\ISerializer;
use Fixtures\ITestActor;

/**
 * Class ActorReferenceTest
 */
class ActorReferenceTest extends DaprTests
{
    private readonly ProxyFactory $proxy_factory;

    public function testInvalidInterface()
    {
        $this->expectException(ReflectionException::class);
        $reference = new ActorReference('id', 'type');
        $reference->bind('no_exist_interface', new ProxyFactory(ProxyFactory::GENERATED, $this->getNewClient()));
    }

    public function testExtractActorFromDynamicProxy()
    {
        $factory   = new ProxyFactory(ProxyFactory::DYNAMIC, $this->getNewClient());
        $actor     = $factory->getGenerator(ITestActor::class, 'TestActor')->getProxy('id');
        $reference = ActorReference::get($actor);
        $this->assertEquals(
            new ActorReference('id', 'TestActor'),
            $reference
        );
    }

    public function testExtractActorFromGeneratedProxy()
    {
        $factory   = new ProxyFactory(ProxyFactory::GENERATED, $this->getNewClient());
        $actor     = $factory->getGenerator(ITestActor::class, 'TestActor')->getProxy('id');
        $reference = ActorReference::get($actor);
        $this->assertEquals(
            new ActorReference('id', 'TestActor'),
            $reference
        );
    }

    public function testBind()
    {
        $reference     = new ActorReference('id', 'TestActor');
        $actor         = $reference->bind(
            ITestActor::class,
            new ProxyFactory(ProxyFactory::GENERATED, $this->getNewClient())
        );
        $newReference = ActorReference::get($actor);
        $this->assertEquals($reference, $newReference);
    }

    public function testGetters()
    {
        $reference = new ActorReference('id', 'TestActor');
        $this->assertSame('id', $reference->getActorId());
        $this->assertSame('TestActor', $reference->getActorType());
    }

    public function testSerialization()
    {
        $reference  = new ActorReference('id', 'TestActor');
        $serializer = $this->container->get(ISerializer::class);
        $this->assertSame(
            json_encode(['ActorId' => 'id', 'ActorType' => 'TestActor']),
            $serializer->asJson($reference)
        );
    }

    public function testDeserialization()
    {
        $reference    = new ActorReference('id', 'TestActor');
        $deserializer = $this->container->get(IDeserializer::class);
        $this->assertEquals(
            $reference,
            $deserializer->fromJson(
                ActorReference::class,
                json_encode(['ActorId' => 'id', 'ActorType' => 'TestActor'])
            )
        );
    }
}
