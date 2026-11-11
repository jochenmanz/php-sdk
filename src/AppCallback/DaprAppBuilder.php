<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\ObjectFactory;
use Dapr\Client\DaprClient;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Builds a working {@see DaprAppHandler} without a container.
 *
 * Every collaborator has a default, and every default can be replaced:
 *
 *     $handler = new DaprAppBuilder()
 *         ->actors(['Counter' => CounterActor::class])
 *         ->fallback($myApp)
 *         ->build();
 *
 * Defaults: Guzzle's `HttpFactory` for PSR-17, a `NullLogger`, {@see ConstructorObjectFactory}, the stock middleware
 * stack (`Tracing`, `TokenAuth`, `ActorToken`, `ApplicationJson`) and an HTTP client for the sidecar at
 * `DAPR_HTTP_PORT` (default `3500`). The default object factory knows the outbound `ActorHandler` and the logger, so
 * actors and states that type-hint them need no extra wiring.
 */
// @mago-expect lint:too-many-properties — one property per overridable default
class DaprAppBuilder
{
    private ?ActorConfig $actorConfig = null;

    private ?LoggerInterface $logger = null;

    private ?ResponseFactoryInterface $responseFactory = null;

    private ?StreamFactoryInterface $streamFactory = null;

    private ?ObjectFactory $objectFactory = null;

    private ?HandlerResolver $handlerResolver = null;

    private ?HttpMiddlewareConfiguration $middleware = null;

    private ?HealthCheck $healthCheck = null;

    private ?Client $httpClient = null;

    private ?DaprClient $daprClient = null;

    private ?ReentrancyTokenContext $reentrancyTokenContext = null;

    private ?RequestHandlerInterface $fallback = null;

    private ?AppCallbacks $callbacks = null;

    /** @var array<string, object> */
    private array $services = [];

    /**
     * @param array<string, class-string> $actors Dapr actor type => actor class
     */
    public function actors(array $actors): static
    {
        return $this->actorConfig(new ActorConfig($actors));
    }

    public function actorConfig(ActorConfig $config): static
    {
        $this->actorConfig = $config;

        return $this;
    }

    public function logger(LoggerInterface $logger): static
    {
        $this->logger = $logger;

        return $this;
    }

    public function responseFactory(ResponseFactoryInterface $factory): static
    {
        $this->responseFactory = $factory;

        return $this;
    }

    public function streamFactory(StreamFactoryInterface $factory): static
    {
        $this->streamFactory = $factory;

        return $this;
    }

    /**
     * Replaces the default factory that builds actors, their states and the state cache. Services added with
     * {@see self::service()} are then ignored.
     */
    public function objectFactory(ObjectFactory $factory): static
    {
        $this->objectFactory = $factory;

        return $this;
    }

    /**
     * Makes a shared service available to actors and states built by the default object factory, by class or
     * interface name.
     */
    public function service(string $type, object $service): static
    {
        $this->services[$type] = $service;

        return $this;
    }

    public function handlerResolver(HandlerResolver $resolver): static
    {
        $this->handlerResolver = $resolver;

        return $this;
    }

    public function middleware(HttpMiddlewareConfiguration $middleware): static
    {
        $this->middleware = $middleware;

        return $this;
    }

    public function healthCheck(HealthCheck $healthCheck): static
    {
        $this->healthCheck = $healthCheck;

        return $this;
    }

    /**
     * Replaces the HTTP client the default `ActorHandler` uses to reach the sidecar.
     */
    public function httpClient(Client $client): static
    {
        $this->httpClient = $client;

        return $this;
    }

    /**
     * Uses the actor handler of an existing client. The handler shares the `ReentrancyTokenContext` that client's
     * `ActorHandler` was built with, so `build()` rejects a client whose `ActorHandler` has none.
     */
    public function daprClient(DaprClient $client): static
    {
        $this->daprClient = $client;

        return $this;
    }

    /**
     * Sets the context shared by the handler, the `ActorToken` middleware and the outbound `ActorHandler`. Set it when
     * you build `ActorToken` middleware yourself; `build()` rejects an `ActorToken` or a `daprClient()` that uses a
     * different context.
     */
    public function reentrancyTokenContext(ReentrancyTokenContext $context): static
    {
        $this->reentrancyTokenContext = $context;

        return $this;
    }

    /**
     * Replaces the registry that {@see self::topic()}, {@see self::pubSubConfiguration()}, {@see self::binding()},
     * {@see self::job()} and {@see self::anyJob()} add to. Call it before them: registrations made on the previous
     * registry stay there.
     */
    public function callbacks(AppCallbacks $callbacks): static
    {
        $this->callbacks = $callbacks;

        return $this;
    }

    /**
     * Registers a topic subscription; see {@see AppCallbacks::topic()}. A `null` handler only declares it.
     */
    public function topic(Subscription $subscription, TopicHandler|Closure|string|null $handler = null): static
    {
        $this->registry()->topic($subscription, $handler);

        return $this;
    }

    /**
     * Registers an input binding; see {@see AppCallbacks::binding()}.
     */
    public function binding(string $name, InputBindingHandler|Closure|string $handler, ?string $route = null): static
    {
        $this->registry()->binding($name, $handler, $route);

        return $this;
    }

    /**
     * Registers the handler of one job; see {@see AppCallbacks::job()}.
     */
    public function job(string $name, JobHandler|Closure|string $handler): static
    {
        $this->registry()->job($name, $handler);

        return $this;
    }

    /**
     * Registers the handler of every job without a handler of its own; see {@see AppCallbacks::anyJob()}.
     */
    public function anyJob(JobHandler|Closure|string $handler): static
    {
        $this->registry()->anyJob($handler);

        return $this;
    }

    /**
     * Declares the configuration's subscriptions without a handler: discovery lists them, and the app or framework
     * serves their routes.
     */
    public function pubSubConfiguration(PubSubConfiguration $configuration): static
    {
        /** @var array<array-key, Subscription> $subscriptions Constructor validation guarantees the readonly collection's elements. */
        $subscriptions = $configuration->subscriptions;
        foreach ($subscriptions as $subscription) {
            $this->topic($subscription);
        }

        return $this;
    }

    /**
     * Serves every request the Dapr handler does not own, such as the app's own routes.
     */
    public function fallback(RequestHandlerInterface $fallback): static
    {
        $this->fallback = $fallback;

        return $this;
    }

    public function build(): DaprAppHandler
    {
        $logger = $this->logger ?? new NullLogger();
        $psr17 = new HttpFactory();
        $tokenContext = SharedTokenContext::resolve(
            $this->daprClient,
            $this->httpClient,
            $this->reentrancyTokenContext,
            $this->middleware,
        );

        $actorHandler = $this->daprClient->actor ?? new ActorHandler(
            $this->httpClient ?? self::sidecarClient(),
            new PromiseHandler(),
            $tokenContext,
        );
        $objectFactory = $this->objectFactory ?? new ConstructorObjectFactory([
            ...$this->services,
            ActorHandler::class => $actorHandler,
            LoggerInterface::class => $logger,
        ]);

        $actorConfig = $this->actorConfig ?? new ActorConfig();
        $runtime = new ActorRuntime(
            $actorConfig,
            new ActorStateManager($actorConfig, $objectFactory, $logger),
            $objectFactory,
            $logger,
        );

        return new DaprAppHandler(
            $runtime,
            $actorConfig,
            $this->healthCheck ?? new HealthCheck(),
            $this->responseFactory ?? $psr17,
            $this->streamFactory ?? $psr17,
            $logger,
            $this->middleware ?? new HttpMiddlewareConfiguration(requestMiddleware: [
                new Tracing(),
                new TokenAuth(),
                new ActorToken($tokenContext),
            ], responseMiddleware: [new ApplicationJson(), new ActorToken($tokenContext)]),
            $this->callbacks ?? new AppCallbacks(),
            $this->handlerResolver ?? new ObjectFactoryHandlerResolver($objectFactory),
            $this->fallback,
            $tokenContext,
        );
    }

    private function registry(): AppCallbacks
    {
        return $this->callbacks ??= new AppCallbacks();
    }

    private static function sidecarClient(): Client
    {
        $port = getenv('DAPR_HTTP_PORT');

        return DaprHttpClient::create([
            'base_uri' => 'http://localhost:' . ($port === false || $port === '' ? '3500' : $port),
            'allow_redirects' => false,
            'headers' => [
                'User-Agent' => 'DaprPHPSDK/v1.2',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }
}
