<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use GuzzleHttp\Psr7\Response;
use LogicException;

final class DaprAppBuilderTest extends AppHandlerTestCase
{
    public function testReplacementClientForwardsReentrancyIdAndIsClearedAfterAFailure(): void
    {
        $context = new ReentrancyTokenContext();
        $this->sidecar = $this->getHttpClientStack([new Response(200, [], '"other"')]);
        $client = DaprClient::create(reentrancyTokenContext: $context, transport: $this->sidecar->client);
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

    public function testBuildRejectsAReplacementClientWithoutAReentrancyContext(): void
    {
        $client = $this->make(DaprClient::class, [
            'actor' => new ActorHandler($this->getHttpClientStack()->client),
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('without a ReentrancyTokenContext');

        new DaprAppBuilder()->daprClient($client)->build();
    }

    public function testBuildRejectsAContextThatDiffersFromTheReplacementClients(): void
    {
        $client = DaprClient::create(transport: $this->getHttpClientStack()->client);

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
        $this->expectException(LogicException::class);

        new DaprAppBuilder()
            ->daprClient(DaprClient::create(transport: $this->getHttpClientStack()->client))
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

    private static function removeFileCache(string $actorId): void
    {
        $cache = new \Dapr\Actors\Cache\FileCache(new ActorReference($actorId, 'CallbackActor'), 'cleanup');
        $cache->clearActor('CallbackActor', $actorId);
    }
}
