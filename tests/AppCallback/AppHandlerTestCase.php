<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\AppCallback\CallbackActor;
use Dapr\Tests\Fixtures\AppCallback\RecordingLogger;
use Dapr\Tests\Mocks\MockedHttpClientContainer;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class AppHandlerTestCase extends DaprTests
{
    protected ?MockedHttpClientContainer $sidecar = null;

    protected RecordingLogger $logger;

    protected ReentrancyTokenContext $context;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();
        CallbackActor::$log = [];
        CallbackActor::$onRemind = null;
        $this->logger = new RecordingLogger();
        $this->context = new ReentrancyTokenContext();
    }

    #[\Override]
    public function tearDown(): void
    {
        putenv('APP_API_TOKEN');
        parent::tearDown();
    }

    /**
     * @param (callable(DaprAppBuilder): mixed)|null $configure
     * @param list<Response> $sidecar
     */
    protected function handler(?callable $configure = null, array $sidecar = []): DaprAppHandler
    {
        $this->sidecar = $this->getHttpClientStack($sidecar);
        $context = $this->context;
        $builder = new DaprAppBuilder()
            ->actorConfig(new ActorConfig(['CallbackActor' => CallbackActor::class], cacheClass: MemoryCache::class, keepActive: true))
            ->transport($this->sidecar->client)
            ->reentrancyTokenContext($context)
            ->logger($this->logger)
            ->middleware(new HttpMiddlewareConfiguration(
                requestMiddleware: [new Tracing(), new TokenAuth(), new ActorToken($context)],
                responseMiddleware: [new ApplicationJson(), new ActorToken($context)],
            ));
        if ($configure !== null) {
            $configure($builder);
        }

        return $builder->build();
    }

    /**
     * @param array<string, string> $headers
     */
    protected function request(string $method, string $path, string $body = '', array $headers = []): ServerRequestInterface
    {
        return new ServerRequest($method, $path, $headers, $body);
    }

    /**
     * @return array<string, mixed>
     */
    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
