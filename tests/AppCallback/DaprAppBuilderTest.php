<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use Dapr\Tests\Fixtures\AppCallback\NeedsActorHandler;
use GuzzleHttp\Psr7\Response;
use LogicException;

final class DaprAppBuilderTest extends AppHandlerTestCase
{
    public function testReplacementClientForwardsReentrancyIdAndIsClearedAfterAFailure(): void
    {
        $context = new ReentrancyTokenContext();
        $this->sidecar = $this->getHttpClientStack([new Response(200, [], '"other"')]);
        $client = $this->daprClientWith(new ActorHandler($this->sidecar->client, $context));
        $handler = new DaprAppBuilder()
            ->actorConfig(new ActorConfig(['CallbackActor' => CallbackActor::class], cacheClass: MemoryCache::class, keepActive: true))
            ->daprClient($client)
            ->build();

        $relayed = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/relay',
            headers: ['Dapr-Reentrancy-Id' => 'turn-1'],
        ));
        $failed = $handler->handle($this->request(
            'PUT',
            '/actors/CallbackActor/a1/method/fail',
            headers: ['Dapr-Reentrancy-Id' => 'turn-2'],
        ));

        self::assertSame(200, $relayed->getStatusCode());
        self::assertSame(['turn-1'], $this->sidecar->history[0]['request']->getHeader('Dapr-Reentrancy-Id'));
        self::assertSame(500, $failed->getStatusCode());
        self::assertFalse($context->hasToken());
    }

    public function testActorsReceiveTheActorHandlerOfTheReplacementClientAsItIs(): void
    {
        $own = new class($this->getHttpClientStack()->client, new ReentrancyTokenContext()) extends ActorHandler {
            public string $name = 'own';
        };
        $factory = new \ReflectionProperty(\Dapr\Actors\Internal\Activation::class, 'factory');

        $handler = new DaprAppBuilder()->daprClient($this->daprClientWith($own))->build();
        $runtime = new \ReflectionProperty($handler, 'runtime')->getValue($handler);
        $activation = new \ReflectionProperty($runtime, 'activation')->getValue($runtime);
        $made = $factory->getValue($activation)->make(NeedsActorHandler::class);

        self::assertSame($own, $made->actors);
    }

    public function testBuildRejectsAReplacementClientWithoutAReentrancyContext(): void
    {
        $client = $this->daprClientWith(new ActorHandler($this->getHttpClientStack()->client));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('without a ReentrancyTokenContext');

        new DaprAppBuilder()->daprClient($client)->build();
    }

    public function testBuildRejectsAContextThatDiffersFromTheReplacementClients(): void
    {
        $client = $this->daprClientWith(
            new ActorHandler($this->getHttpClientStack()->client, new ReentrancyTokenContext()),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('differs from the context');

        new DaprAppBuilder()->daprClient($client)->reentrancyTokenContext(new ReentrancyTokenContext())->build();
    }

    public function testBuildRejectsActorTokenMiddlewareWithAnotherContext(): void
    {
        $builder = new DaprAppBuilder()->middleware(new HttpMiddlewareConfiguration(
            requestMiddleware: [new ActorToken(new ReentrancyTokenContext())],
        ));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ActorToken');

        $builder->build();
    }

    public function testBuildAcceptsActorTokenMiddlewareThatSharesTheContext(): void
    {
        $context = new ReentrancyTokenContext();
        $handler = new DaprAppBuilder()
            ->reentrancyTokenContext($context)
            ->middleware(new HttpMiddlewareConfiguration(requestMiddleware: [new ActorToken($context)]))
            ->build();

        self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
    }

    public function testBuildRejectsTwoReplacementClients(): void
    {
        $context = new ReentrancyTokenContext();
        $actors = new ActorHandler($this->getHttpClientStack()->client, $context);

        $this->expectException(LogicException::class);

        new DaprAppBuilder()
            ->daprClient($this->daprClientWith($actors))
            ->transport($this->getHttpClientStack()->client)
            ->build();
    }

    public function testBuilderDefaultsHostAStatefulActorWithoutExtraWiring(): void
    {
        $this->sidecar = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = new DaprAppBuilder()
            ->actors(['CallbackActor' => CallbackActor::class])
            ->transport($this->sidecar->client)
            ->build();
        $actorId = 'builder-' . bin2hex(random_bytes(4));

        try {
            $response = $handler->handle($this->request('PUT', "/actors/CallbackActor/{$actorId}/method/bump"));
        } finally {
            self::removeFileCache($actorId);
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1', (string) $response->getBody());
        self::assertSame("/v1.0/actors/CallbackActor/{$actorId}/state", $this->sidecar->history[1]['request']->getUri()->getPath());
    }

    public function testBuilderBuildsWithAllDefaultsAndNoSidecar(): void
    {
        $handler = new DaprAppBuilder()->build();

        $config = $handler->handle($this->request('GET', '/dapr/config'));

        self::assertSame(200, $config->getStatusCode());
        self::assertSame(['entities' => []], $this->json($config));
        self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
    }

    private function daprClientWith(ActorHandler $actors): DaprClient
    {
        return new DaprClient(
            state: $this->createStub(StateHandler::class),
            actor: $actors,
            pubsub: $this->createStub(PubSubHandler::class),
            secret: $this->createStub(SecretsHandler::class),
            binding: $this->createStub(BindingHandler::class),
            invoke: $this->createStub(InvokeHandler::class),
            sidecar: $this->createStub(SidecarHandler::class),
            workflow: $this->createStub(WorkflowHandler::class),
            configuration: $this->createStub(ConfigurationHandler::class),
            lock: $this->createStub(LockHandler::class),
            metadata: $this->createStub(MetadataHandler::class),
            jobs: $this->createStub(\Dapr\Client\Handlers\JobsHandler::class),
            crypto: $this->createStub(\Dapr\Client\Handlers\CryptoHandler::class),
            conversation: $this->createStub(\Dapr\Client\Handlers\ConversationHandler::class),
            binaryStore: $this->createStub(\Dapr\Client\Handlers\BinaryStoreHandler::class),
            search: $this->createStub(\Dapr\Client\Handlers\SearchHandler::class),
            vector: $this->createStub(\Dapr\Client\Handlers\VectorHandler::class),
        );
    }

    private static function removeFileCache(string $actorId): void
    {
        $cache = new \Dapr\Actors\Cache\FileCache(new ActorReference($actorId, 'CallbackActor'), 'cleanup');
        $cache->clearActor('CallbackActor', $actorId);
    }
}
