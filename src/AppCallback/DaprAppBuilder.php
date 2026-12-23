<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\Internal\SharedTokenContext;
use Dapr\Client\DaprClient;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscription;
use Dapr\Workflow\Registry;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// @mago-expect lint:too-many-properties,too-many-methods,cyclomatic-complexity — one property and one setter per overridable default or callback kind
final class DaprAppBuilder
{
    private ?ActorConfig $actorConfig = null;

    private ?LoggerInterface $logger = null;

    private ?ResponseFactoryInterface $responseFactory = null;

    private ?StreamFactoryInterface $streamFactory = null;

    private ?ObjectFactory $objectFactory = null;

    private ?HandlerResolver $handlerResolver = null;

    private ?HttpMiddlewareConfiguration $middleware = null;

    private ?HealthCheck $healthCheck = null;

    private ?ClientInterface $httpClient = null;

    private ?SidecarTransport $transport = null;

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
     * Replaces the default factory used to create actors, actor state objects, and state caches. Services added with
     * {@see self::service()} are then ignored.
     */
    public function objectFactory(ObjectFactory $factory): static
    {
        $this->objectFactory = $factory;

        return $this;
    }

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

    public function httpClient(ClientInterface $client): static
    {
        $this->httpClient = $client;

        return $this;
    }

    public function transport(SidecarTransport $transport): static
    {
        $this->transport = $transport;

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
     * Replaces the registry used by {@see self::topic()}, {@see self::subscriber()},
     * {@see self::pubSubConfiguration()}, {@see self::binding()}, {@see self::job()}, {@see self::anyJob()},
     * {@see self::workflows()}, and {@see self::invocation()}. Call this before registering any callbacks.
     *
     * @throws IllegalStateTransition when a registry is already in use, since its registrations would be lost
     */
    public function callbacks(AppCallbacks $callbacks): static
    {
        if ($this->callbacks !== null && $this->callbacks !== $callbacks) {
            throw new IllegalStateTransition(
                'callbacks() must be called before topic(), subscriber(), pubSubConfiguration(), binding(), job(), '
                . 'anyJob(), workflows(), invocation(), or any earlier callbacks(); otherwise their registrations '
                . 'would be discarded. Register everything on a single AppCallbacks instance.',
            );
        }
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
     * Registers handler classes for the topics their {@see Subscription} attributes name; see
     * {@see AppCallbacks::subscriber()}.
     *
     * @param class-string<TopicHandler> ...$handlers
     */
    public function subscriber(string ...$handlers): static
    {
        foreach ($handlers as $handler) {
            $this->registry()->subscriber($handler);
        }

        return $this;
    }

    public function binding(string $name, InputBindingHandler|Closure|string $handler, ?string $route = null): static
    {
        $this->registry()->binding($name, $handler, $route);

        return $this;
    }

    /**
     * @param non-empty-list<string> $httpMethods
     */
    public function invocation(
        string $method,
        InvocationHandler|Closure|string $handler,
        array $httpMethods = AppCallbacks::HTTP_METHODS,
    ): static {
        $this->registry()->invocation($method, $handler, $httpMethods);

        return $this;
    }

    public function job(string $name, JobHandler|Closure|string $handler): static
    {
        $this->registry()->job($name, $handler);

        return $this;
    }

    /**
     * Registers workflows and activities dispatched by a worker; see {@see AppCallbacks::workflows()}.
     */
    public function workflows(Registry $registry, #[\SensitiveParameter] ?string $secret = null): static
    {
        $this->registry()->workflows($registry, $secret);

        return $this;
    }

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
            $this->httpClient ?? $this->transport,
            $this->reentrancyTokenContext,
            $this->middleware,
        );

        $actorHandler = $this->daprClient->actor ?? new ActorHandler(
            $this->transport ?? new GuzzleTransport(
                $this->httpClient ?? DaprHttpClient::fromEnvironment(logger: $logger),
            ),
            reentrancyTokenContext: $tokenContext,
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
            $actorHandler,
        );

        return new DaprAppHandler(
            $runtime,
            $actorConfig,
            $this->healthCheck ?? new HealthCheck(),
            $this->responseFactory ?? $psr17,
            $this->streamFactory ?? $psr17,
            $logger,
            $this->middleware ?? HttpMiddlewareConfiguration::defaults(new ActorToken($tokenContext)),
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
}
