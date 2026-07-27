<?php

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\Actors\Internal\Caches\MemoryCache;
use Dapr\Actors\Internal\KeyResponse;
use Dapr\exceptions\DaprException;
use DI\DependencyException;
use DI\NotFoundException;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

/**
 * Class ActorStateTest
 */
class ActorStateTest extends DaprTests
{
    /**
     * @throws DaprException
     * @throws DependencyException
     * @throws NotFoundException|ReflectionException
     */
    public function testSaveEmptyTransaction()
    {
        $stack = $this->getHttpClientStack([]);
        $handler = $this->getNewActorHandler($stack->client);
        $state = $this->getStartedState('type', uniqid(), $handler);
        $state->saveState();
        $this->assertTrue(true); // no exception thrown
    }

    /**
     * @param string $type
     * @param string $id
     *
     * @return ActorState
     * @throws ReflectionException
     */
    private function getStartedState(string $type, string $id, \Dapr\Client\Handlers\ActorHandler $handler): ActorState
    {
        $state = $this->getState();
        $this->beginTransaction(
            $state,
            new ActorReference($id, $type),
            $handler,
            new MemoryCache(new ActorReference($type, $id), 'test')
        );

        return $state;
    }

    private function getState(): ActorState
    {
        return new class(
            $this->resolve(\Psr\Log\LoggerInterface::class),
            $this->resolve(\Dapr\Serialization\ISerializer::class),
            $this->resolve(\Dapr\Deserialization\IDeserializer::class),
        ) extends ActorState {
            public function __construct(
                \Psr\Log\LoggerInterface $logger,
                \Dapr\Serialization\ISerializer $serializer,
                \Dapr\Deserialization\IDeserializer $deserializer,
            ) {
                parent::__construct($logger, $serializer, $deserializer);
            }

            public string $state = 'initial';
        };
    }

    /**
     * @param ActorState $state
     * @param string $type
     * @param string $id
     *
     * @throws ReflectionException
     */
    private function beginTransaction(
        ActorState $state,
        ActorReference $reference,
        \Dapr\Client\Handlers\ActorHandler $handler,
        CacheInterface $cache
    ) {
        $reflection = new ReflectionClass($state);
        $reflection = $reflection->getParentClass();
        $property = $reflection->getProperty('actorHandler');
        $property->setValue($state, $handler);
        $method = $reflection->getMethod('beginTransaction');
        $method->invoke($state, $reference, $cache);
    }

    /**
     * @throws DaprException
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ReflectionException
     */
    public function testSave()
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $state = $this->getStartedState('actor', 'id', $handler);
        $state->state = 'ok';

        $state->saveState();
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri('/v1.0/actors/actor/id/state', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    [
                        'operation' => 'upsert',
                        'request' => [
                            'key' => 'state',
                            'value' => 'ok',
                        ],
                    ],
                ]
            ),
            $request
        );

        unset($state->state);

        $state->saveState();
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri('/v1.0/actors/actor/id/state', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    [
                        'operation' => 'delete',
                        'request' => [
                            'key' => 'state',
                        ],
                    ],
                ]
            ),
            $request
        );
    }

    /**
     * @throws ReflectionException
     */
    public function testSaveInvalidProp()
    {
        $handler = $this->createStub(\Dapr\Client\Handlers\ActorHandler::class);
        $state = $this->getStartedState('type', uniqid(), $handler);
        $this->expectException(InvalidArgumentException::class);
        $state->no_prop = true;
    }

    /**
     * @throws ReflectionException
     */
    public function testLoadingValue()
    {
        $stack = $this->getHttpClientStack([new Response(KeyResponse::SUCCESS, body: '"hello world"')]);
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('type', $id, $handler);

        $this->assertSame('hello world', $state->state);
        $this->assertSame('hello world', $state->state);

        $request = $this->getLastRequest($stack);
        $this->assertRequestUri("/v1.0/actors/type/$id/state/state", $request);
        $this->assertRequestMethod('GET', $request);
    }

    /**
     * @throws ReflectionException
     */
    public function testLoadingNoValue()
    {
        $stack = $this->getHttpClientStack([new Response(KeyResponse::KEY_NOT_FOUND)]);
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('type', $id, $handler);

        $this->assertSame('initial', $state->state);
        $this->assertSame('initial', $state->state);
        $request = $this->getLastRequest($stack);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri("/v1.0/actors/type/$id/state/state", $request);
    }

    /**
     * @throws ReflectionException
     */
    public function testLoadingNoActor()
    {
        $stack = $this->getHttpClientStack([new Response(KeyResponse::ACTOR_NOT_FOUND)]);
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('nope', $id, $handler);

        $this->expectException(DaprException::class);

        $state->state;
    }

    /**
     * @throws ReflectionException
     */
    public function testIsSet()
    {
        $stack = $this->getHttpClientStack(
            [new Response(KeyResponse::SUCCESS, body: '"test"'), new Response(KeyResponse::SUCCESS, body: 'null')]
        );
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('type', $id, $handler);

        $this->assertTrue(isset($state->state));
        $this->assertTrue(isset($state->state));
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri("/v1.0/actors/type/$id/state/state", $request);
        $this->assertRequestMethod('GET', $request);

        $state->rollBack();

        $this->assertFalse(isset($state->state));
        $request = $this->getLastRequest($stack);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri("/v1.0/actors/type/$id/state/state", $request);
    }
}
