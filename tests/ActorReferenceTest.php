<?php

use Dapr\Actors\ActorAddress;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Generators\ProxyFactory;
use Dapr\Client\Handlers\ActorHandler;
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
        $reference->bind('no_exist_interface', new ProxyFactory(ProxyFactory::GENERATED, $this->createStub(ActorHandler::class)));
    }

    public function testExtractActorFromDynamicProxy()
    {
        $factory   = new ProxyFactory(ProxyFactory::DYNAMIC, $this->createStub(ActorHandler::class));
        $actor     = $factory->getGenerator(ITestActor::class, 'TestActor')->getProxy('id');
        $reference = ActorReference::get($actor);
        $this->assertEquals(
            new ActorReference('id', 'TestActor'),
            $reference
        );
    }

    public function testExtractActorFromGeneratedProxy()
    {
        $factory   = new ProxyFactory(ProxyFactory::GENERATED, $this->createStub(ActorHandler::class));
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
            new ProxyFactory(ProxyFactory::GENERATED, $this->createStub(ActorHandler::class))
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
        $serializer = $this->resolve(ISerializer::class);
        $this->assertSame(
            json_encode(['ActorId' => 'id', 'ActorType' => 'TestActor']),
            $serializer->asJson($reference)
        );
    }

    public function testDeserialization()
    {
        $reference    = new ActorReference('id', 'TestActor');
        $deserializer = $this->resolve(IDeserializer::class);
        $this->assertEquals(
            $reference,
            $deserializer->fromJson(
                ActorReference::class,
                json_encode(['ActorId' => 'id', 'ActorType' => 'TestActor'])
            )
        );
    }
}
