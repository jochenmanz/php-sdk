<?php

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\Actors\Internal\Caches\MemoryCache;
use Dapr\Actors\Internal\KeyResponse;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\exceptions\DaprException;
use Dapr\State\Internal\Transaction;
use DI\DependencyException;
use DI\NotFoundException;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class ActorStateTest extends DaprTests
{
    public function testSaveEmptyTransaction(): void
    {
        $stack = $this->getHttpClientStack([]);
        $handler = $this->getNewActorHandler($stack->client);
        $state = $this->getStartedState('type', uniqid(), $handler);
        $state->saveState();
        $this->assertTrue(true);
    }



    private function getStartedState(string $type, string $id, ActorHandler $handler): ActorState
    {
        $state = $this->getState($handler);
        $state->init(
            new ActorReference($id, $type),
            new MemoryCache(new ActorReference($type, $id), 'test'),
        );

        return $state;
    }

    private function getState(ActorHandler $handler): ActorState
    {
        return new class(
            $handler,
            $this->resolve(\Psr\Log\LoggerInterface::class),
        ) extends ActorState {
            public function __construct(
                ActorHandler $actorHandler,
                \Psr\Log\LoggerInterface $logger,
            ) {
                parent::__construct($actorHandler, $logger);
            }

            public string $state = 'initial';
        };
    }

    public function testSave(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $state = $this->getStartedState('actor', 'id', $handler);
        $state->state = 'ok';

        $state->saveState();
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri('/v1.0/actors/actor/id/state', $request);
        $this->assertRequestBody(
            json_encode([
                [
                    'operation' => 'upsert',
                    'request' => [
                        'key' => 'state',
                        'value' => 'ok',
                    ],
                ],
            ]),
            $request,
        );

        unset($state->state);

        $state->saveState();
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri('/v1.0/actors/actor/id/state', $request);
        $this->assertRequestBody(
            json_encode([
                [
                    'operation' => 'delete',
                    'request' => [
                        'key' => 'state',
                    ],
                ],
            ]),
            $request,
        );
    }

    public function testSaveInvalidProp(): void
    {
        $handler = $this->createStub(ActorHandler::class);
        $state = $this->getStartedState('type', uniqid(), $handler);
        $this->expectException(InvalidArgumentException::class);
        $state->no_prop = true;
    }

    public function testLoadingValue(): void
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

    public function testLoadingNoValue(): void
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

    public function testSaveActorStateStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $transaction = new Transaction();
        $transaction->upsert('key', 'value');
        $this->assertTrue($handler->saveActorState($reference, $transaction));
    }

    public function testSaveActorStateNon204ReturnsFalse(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $transaction = new Transaction();
        $transaction->upsert('key', 'value');
        $this->assertFalse($handler->saveActorState($reference, $transaction));
    }

    public function testCreateActorReminderStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $reminder = new \Dapr\Actors\Reminder('test', new \DateInterval('PT1S'), []);
        $this->assertTrue($handler->createActorReminder($reference, $reminder));
    }

    public function testCreateActorTimerStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $timer = new \Dapr\Actors\Timer('test', new \DateInterval('PT1S'), new \DateInterval('PT1S'), 'method');
        $this->assertTrue($handler->createActorTimer($reference, $timer));
    }

    public function testDeleteActorReminderStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $this->assertTrue($handler->deleteActorReminder($reference, 'test'));
    }

    public function testDeleteActorTimerStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $this->assertTrue($handler->deleteActorTimer($reference, 'test'));
    }

    public function testLoadingNoActor(): void
    {
        $stack = $this->getHttpClientStack([new Response(KeyResponse::ACTOR_NOT_FOUND)]);
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('nope', $id, $handler);

        $this->expectException(DaprException::class);

        $state->state;
    }

    public function testIsSet(): void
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
