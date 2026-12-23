<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\AppCallback\Internal\ObjectFactoryHandlerResolver;
use Dapr\AppCallback\Internal\SharedTokenContext;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Helpers\Internal\ErrorLogger;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\Subscription;
use Dapr\Workflow\Registry;
use InvalidArgumentException;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

// @mago-expect lint:too-many-properties,too-many-methods — one property and one setter per overridable default or callback kind
final class DaprAppBuilder
{
    private ?ActorConfig $actorConfig = null;

    private ?LoggerInterface $logger = null;

    private ?ObjectFactory $objectFactory = null;

    private ?HandlerResolver $handlerResolver = null;

    private ?HttpMiddlewareConfiguration $middleware = null;

    private ?HealthCheck $healthCheck = null;

    private ?SidecarTransport $transport = null;

    private ?DaprClient $daprClient = null;

    private ?ReentrancyTokenContext $reentrancyTokenContext = null;

    private ?RequestHandlerInterface $fallback = null;

    /** @var array<string, object> */
    private array $services = [];

    private readonly AppCallbacks $callbacks;

    public function __construct()
    {
        $this->callbacks = new AppCallbacks();
    }

    /**
     * @param array<string, class-string<Actor>> $actors Dapr actor type => actor class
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

    /**
     * Replaces the default logger, which writes to PHP's error log and leaves out debug messages.
     */
    public function logger(LoggerInterface $logger): static
    {
        $this->logger = $logger;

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

    /**
     * Offers an object to the constructors of handler, actor and actor state classes that name its type. The
     * {@see DaprClient}, its `ActorHandler` and the logger need no registration.
     *
     * @param class-string $type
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

    public function transport(SidecarTransport $transport): static
    {
        $this->transport = $transport;

        return $this;
    }

    /**
     * Uses an existing client instead of `DaprClient::create()`, for actors and for handler classes that ask for a
     * `DaprClient`. The app handler shares the `ReentrancyTokenContext` that client's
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
     * Registers a topic subscription.
     *
     * Accepts a {@see TopicHandler}, a closure (one that returns nothing counts as {@see DeliveryStatus::Success}), or an identifier for
     * {@see HandlerResolver}. Pass `null` to only declare the subscription: discovery lists it, and the fallback handler
     * or the framework serves its route.
     *
     * @param TopicHandler|(Closure(TopicEvent): (DeliveryStatus|null|void))|string|null $handler
     */
    public function topic(Subscription $subscription, TopicHandler|Closure|string|null $handler = null): static
    {
        $this->callbacks->topic($subscription, $handler);

        return $this;
    }

    /**
     * Registers handler classes for the topics their {@see Subscription} attributes name. Each is built through the
     * {@see HandlerResolver} when its first event arrives. An explicit {@see self::topic()} for the same handler,
     * component and topic overrides the attribute, whichever comes first.
     *
     * @param class-string<TopicHandler> ...$handlers
     *
     * @throws InvalidArgumentException when a class does not implement `TopicHandler` or declares no subscriptions
     */
    public function subscriber(string ...$handlers): static
    {
        foreach ($handlers as $handler) {
            $this->callbacks->subscriber($handler);
        }

        return $this;
    }

    /**
     * Registers an input binding handler.
     *
     * Accepts an {@see InputBindingHandler}, a closure, or an identifier for
     * {@see HandlerResolver}. `$route` must match the component's `route` metadata (defaults to `'/' . $name`); its
     * leading slash is optional.
     *
     * @param InputBindingHandler|(Closure(BindingEvent): mixed)|string $handler
     */
    public function binding(string $name, InputBindingHandler|Closure|string $handler, ?string $route = null): static
    {
        $this->callbacks->binding($name, $handler, $route);

        return $this;
    }

    /**
     * Registers a method callable by other apps through service invocation.
     *
     * Accepts an {@see InvocationHandler}, a closure, or an identifier for
     * {@see HandlerResolver}. The sidecar forwards requests to `/{$method}`; templates such as `orders/{id}` are
     * supported.
     *
     * @param InvocationHandler|(Closure(InvocationEvent): mixed)|string $handler
     * @param non-empty-list<string> $httpMethods `GET`, `POST`, `PUT`, `DELETE` and `PATCH` when omitted
     */
    public function invocation(
        string $method,
        InvocationHandler|Closure|string $handler,
        array $httpMethods = AppCallbacks::HTTP_METHODS,
    ): static {
        $this->callbacks->invocation($method, $handler, $httpMethods);

        return $this;
    }

    /**
     * Registers a handler for the named job.
     *
     * Accepts a {@see JobHandler}, a closure (its result is ignored), or an identifier for
     * {@see HandlerResolver}.
     *
     * Because the sidecar appends the job name verbatim to `/job/{name}`, {@see self::build()} rejects empty names, `.`,
     * `..`, and names containing `/`, `%`, `?`, `#`, or control characters, as it does duplicates.
     *
     * @param JobHandler|(Closure(JobEvent): mixed)|string $handler
     */
    public function job(string $name, JobHandler|Closure|string $handler): static
    {
        $this->callbacks->job($name, $handler);

        return $this;
    }

    /**
     * Registers a handler for every job without a handler of its own; see {@see self::job()}.
     *
     * @param JobHandler|(Closure(JobEvent): mixed)|string $handler
     */
    public function anyJob(JobHandler|Closure|string $handler): static
    {
        $this->callbacks->anyJob($handler);

        return $this;
    }

    /**
     * Registers workflows and activities dispatched by a {@see \Dapr\Workflow\WorkflowWorker}.
     *
     * @param string|null $secret shared signing secret (defaults to `APP_API_TOKEN`); if unset, all requests are rejected
     */
    public function workflows(Registry $registry, #[\SensitiveParameter] ?string $secret = null): static
    {
        $this->callbacks->workflows($registry, $secret);

        return $this;
    }

    /**
     * Sets the handler of every request that is not a callback of the sidecar.
     */
    public function fallback(RequestHandlerInterface $fallback): static
    {
        $this->fallback = $fallback;

        return $this;
    }

    public function build(): DaprAppHandler
    {
        $logger = $this->logger ?? new ErrorLogger();
        $tokenContext = SharedTokenContext::resolve(
            $this->daprClient,
            $this->transport,
            $this->reentrancyTokenContext,
            $this->middleware,
        );

        $client = $this->daprClient ?? DaprClient::create(
            logger: $logger,
            reentrancyTokenContext: $tokenContext,
            transport: $this->transport,
        );
        // Most requests of a PHP-FPM worker are events, which need neither the actor handler nor the runtime: PHP creates
        // them on first use. The client of an application may have an actor handler of its own class, which is taken as it is.
        $actors = $this->daprClient === null
            ? new \ReflectionClass(ActorHandler::class)->newLazyProxy(static fn(): ActorHandler => $client->actor)
            : $client->actor;
        $objectFactory = $this->objectFactory ?? new ConstructorObjectFactory([
            DaprClient::class => $client,
            ...$this->services,
            ActorHandler::class => $actors,
            LoggerInterface::class => $logger,
        ]);

        $actorConfig = $this->actorConfig ?? new ActorConfig();
        /** @var ActorRuntime $runtime */
        $runtime = new \ReflectionClass(ActorRuntime::class)->newLazyGhost(static fn(ActorRuntime $new) => $new->__construct(
            $actorConfig,
            new ActorStateManager($actorConfig, $objectFactory, $logger),
            $objectFactory,
            $logger,
            $client->actor,
        ));

        return new DaprAppHandler(
            $runtime,
            $actorConfig,
            $this->healthCheck ?? new HealthCheck(),
            $logger,
            $this->middleware ?? HttpMiddlewareConfiguration::defaults(new ActorToken($tokenContext)),
            $this->callbacks,
            $this->handlerResolver ?? new ObjectFactoryHandlerResolver($objectFactory),
            $this->fallback,
            $tokenContext,
        );
    }
}
