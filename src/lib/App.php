<?php

declare(strict_types=1);

namespace Dapr;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\IActor;
use Dapr\Actors\Reminder;
use Dapr\Deserialization\InvokerParameterResolver;
use Dapr\exceptions\Http\NotFound;
use Dapr\Http\SapiEmitter;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Middleware\IRequestMiddleware;
use Dapr\Middleware\IResponseMiddleware;
use Dapr\PubSub\Subscriptions;
use Dapr\Serialization\ISerializer;
use DI\ContainerBuilder;
use DI\DependencyException;
use DI\FactoryInterface;
use DI\NotFoundException;
use Exception;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Invoker\Exception\InvocationException;
use Invoker\Exception\NotCallableException;
use Invoker\Exception\NotEnoughParametersException;
use Invoker\Invoker;
use Invoker\ParameterResolver\AssociativeArrayResolver;
use Invoker\ParameterResolver\Container\TypeHintContainerResolver;
use Invoker\ParameterResolver\DefaultValueResolver;
use Invoker\ParameterResolver\ResolverChain;
use Invoker\ParameterResolver\TypeHintResolver;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Class App
 * @package Dapr
 */
class App implements MiddlewareInterface
{
    private bool $routesRegistered = false;

    private null|SapiEmitter $emitter = null;

    /**
     * App constructor.
     *
     * @param ContainerInterface $container
     * @param FactoryInterface $factory
     * @param ISerializer $serializer
     * @param HttpFactory $psr17Factory
     * @param LoggerInterface $logger
     * @param RouteCollector $routeCollector
     * @param HttpMiddlewareConfiguration $middleware
     */
    public function __construct(
        protected ContainerInterface $container,
        protected FactoryInterface $factory,
        protected ISerializer $serializer,
        protected HttpFactory $psr17Factory,
        protected LoggerInterface $logger,
        protected RouteCollector $routeCollector,
        protected HttpMiddlewareConfiguration $middleware,
    ) {}

    /**
     * Create a dapr app
     *
     * @param ContainerInterface|null $container
     * @param callable|null $configure
     *
     * @return App
     * @throws DependencyException
     * @throws NotFoundException
     * @throws Exception
     */
    public static function create(ContainerInterface|null $container = null, callable|null $configure = null): App
    {
        if ($container === null) {
            $builder = new ContainerBuilder();
            $builder->addDefinitions(__DIR__ . '/../config.php');
            if ($configure !== null) {
                $configure($builder);
            }
            $container = $builder->build();
        }

        return $container->get(App::class);
    }

    /**
     * Set the SAPI emitter for use with start().
     *
     * This is a backward-compatibility method for frameworkless hosts.
     * Framework integrations should use process() instead.
     */
    public function setEmitter(SapiEmitter $emitter): static
    {
        $this->emitter = $emitter;
        return $this;
    }

    /**
     * @param string $route
     * @param callable $callback
     */
    public function post(string $route, callable $callback): void
    {
        $this->routeCollector->addRoute('POST', $route, $callback);
    }

    /**
     * @param string $route
     * @param callable $callback
     */
    public function options(string $route, callable $callback): void
    {
        $this->routeCollector->addRoute('OPTIONS', $route, $callback);
    }

    /**
     * @param string $route
     * @param callable $callback
     */
    public function patch(string $route, callable $callback): void
    {
        $this->routeCollector->addRoute('PATCH', $route, $callback);
    }

    /**
     * @param string $route
     * @param callable $callback
     */
    public function any(string $route, callable $callback): void
    {
        $this->routeCollector->addRoute(['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH'], $route, $callback);
    }

    /**
     * Serve the request (SAPI host entry point).
     *
     * This method is a convenience wrapper for frameworkless hosts.
     * For framework integrations, prefer using `process()` as a PSR-15 middleware.
     *
     * @param ServerRequestInterface|null $request
     *
     * @throws \LogicException If no emitter has been configured via setEmitter()
     */
    public function start(null|ServerRequestInterface $request = null): void
    {
        if ($this->emitter === null) {
            throw new \LogicException(
                'No SAPI emitter configured. Call setEmitter() before start(), or use process() instead.',
            );
        }

        try {
            $request ??= ServerRequest::fromGlobals();
            $response = $this->handleRequest($this->applyRequestMiddleware($request));
        } catch (NotFound $exception) {
            $response = $this->psr17Factory->createResponse(404)->withAddedHeader('Content-Type', 'application/json');
            $this->logger->info('Route threw a NotFound exception, returning 404.', ['exception' => $exception]);
        } catch (Throwable $exception) {
            $response = $this->psr17Factory
                ->createResponse(500)
                ->withBody($this->psr17Factory->createStream($this->serializer->asJson($exception)))
                ->withHeader('Content-Type', 'application/json');
            $this->logger->critical('Failed due to {exception}', ['exception' => $exception]);
        }
        $this->emitter->emit($this->applyResponseMiddleware($response));
    }

    /**
     * Register default Dapr routes (actors, pubsub, health).
     * This method is idempotent — calling it multiple times has no effect.
     */
    public function registerDefaultRoutes(): void
    {
        if ($this->routesRegistered) {
            return;
        }

        $this->addDaprRoutes($this);
        $this->routesRegistered = true;
    }

    /**
     * @param App $app
     */
    private function addDaprRoutes(App $app): void
    {
        /**
         * Actors
         */
        // deactivate an actor
        $app->delete('/actors/{actorType}/{actorId}', function (
            string $actorType,
            string $actorId,
            ActorRuntime $runtime,
        ) {
            $runtime->resolveActor(
                new ActorReference($actorId, $actorType),
                fn(IActor $actor) => $runtime->deactivateActor($actor, $actorType),
            );
        });
        // allow calling an actor
        $app->put('/actors/{actorType}/{actorId}/method/{methodName}[/{reminderName}]', function (
            RequestInterface $request,
            ResponseInterface $response,
            string $actorType,
            string $actorId,
            string $methodName,
            null|string $reminderName,
            ActorRuntime $runtime,
        ) {
            $arg = json_decode($request->getBody()->getContents(), true);
            if ($methodName === 'remind') {
                $runtime->resolveActor(
                    new ActorReference($actorId, $actorType),
                    fn(IActor $actor) => $actor->remind($reminderName, Reminder::fromApi($reminderName, $arg)),
                );
            } elseif ($methodName === 'timer') {
                return $runtime->resolveActor(
                    new ActorReference($actorId, $actorType),
                    fn(IActor $actor) => $response->withBody($this->serializeAsStream($runtime->doMethod(
                        $actor,
                        $arg['callback'],
                        $arg['data'],
                    ))),
                );
            } else {
                return $runtime->resolveActor(
                    new ActorReference($actorId, $actorType),
                    fn(IActor $actor) => $response->withBody($this->serializeAsStream($runtime->doMethod(
                        $actor,
                        $methodName,
                        $arg,
                    ))),
                );
            }

            return $response;
        });
        // handle configuration
        $app->get('/dapr/config', fn(ActorConfig $config) => $config);
        $app->get('/healthz', fn(HealthCheck $check, ResponseInterface $response) => $response->withStatus(
            $check->doHealthCheck() ? 200 : 500,
        ));
        /**
         * Publish/Subscribe
         */
        $app->get('/dapr/subscribe', fn(Subscriptions $subscriptions) => $subscriptions);
    }

    /**
     * @param string $route
     * @param callable $callback
     */
    public function delete(string $route, callable $callback): void
    {
        $this->routeCollector->addRoute('DELETE', $route, $callback);
    }

    /**
     * @param string $route
     * @param callable $callback
     */
    public function put(string $route, callable $callback): void
    {
        $this->routeCollector->addRoute('PUT', $route, $callback);
    }

    /**
     * @param mixed $data
     *
     * @return StreamInterface
     */
    private function serializeAsStream(mixed $data): StreamInterface
    {
        return $this->psr17Factory->createStream($this->serializer->asJson($data));
    }

    public function get(string $route, callable $callback): void
    {
        $this->routeCollector->addRoute('GET', $route, $callback);
    }

    /**
     * Creates and handles a request
     *
     * @param RequestInterface $request
     *
     * @return ResponseInterface
     * @throws InvocationException
     * @throws NotCallableException
     * @throws NotEnoughParametersException
     */
    private function handleRequest(RequestInterface $request): ResponseInterface
    {
        $this->logger->debug('Handling request: {method} {uri}', [
            'method' => $request->getMethod(),
            'uri' => $request->getUri(),
        ]);

        $response = $this->psr17Factory->createResponse();

        $this->container->set(RequestInterface::class, $request);
        $this->container->set(ResponseInterface::class, $response);

        $parameters = ['request' => $request, 'response' => $response];

        $dispatcher = new Dispatcher\GroupCountBased($this->routeCollector->getData());

        $routeInfo = $dispatcher->dispatch($request->getMethod(), $request->getUri()->getPath());
        switch ($routeInfo[0]) {
            case Dispatcher::NOT_FOUND:
            default:
                return $response->withStatus(404);
            case Dispatcher::METHOD_NOT_ALLOWED:
                $allowedMethods = $routeInfo[1];

                return $response->withStatus(405)->withAddedHeader('Allow', implode(',', $allowedMethods));
            case Dispatcher::FOUND:
                $parameters += $routeInfo[2];
                $callback = $routeInfo[1];

                $actualResponse = $response;
                $response = $this->run($callback, $parameters);

                if ($response instanceof ResponseInterface) {
                    return $response;
                }

                if (is_array($response) && isset($response['code'])) {
                    if (isset($response['code'])) {
                        $actualResponse = $actualResponse->withStatus($response['code']);
                    }
                    if (isset($response['body'])) {
                        $actualResponse = $actualResponse->withBody($this->serializeAsStream($response['body']));
                    }

                    return $actualResponse;
                }

                if ($response instanceof DaprResponse) {
                    $actualResponse = $actualResponse
                        ->withStatus($response->code)
                        ->withBody($this->serializeAsStream($response->data));

                    foreach ($response->headers as $header => $value) {
                        $actualResponse = $actualResponse->withHeader($header, $value);
                    }

                    return $actualResponse;
                }

                return $actualResponse->withBody($this->serializeAsStream($response));
        }
    }

    /**
     * Invoke a callable with resolved parameters.
     *
     * @param callable $callback
     * @param array $parameters Explicit parameters to pass to the callback
     *
     * @return mixed
     * @throws InvocationException
     * @throws NotCallableException
     * @throws NotEnoughParametersException
     */
    public function run(callable $callback, array $parameters = []): mixed
    {
        $resolvers = [
            $this->container->get(InvokerParameterResolver::class),
            new AssociativeArrayResolver(),
            new TypeHintResolver(),
            new TypeHintContainerResolver($this->container),
            new DefaultValueResolver(),
        ];

        $invoker = new Invoker(new ResolverChain($resolvers), $this->container);

        return $invoker->call($callback, $parameters);
    }

    protected function applyRequestMiddleware(RequestInterface $request): RequestInterface
    {
        foreach ($this->middleware->requestMiddleware as $middleware) {
            if ($middleware instanceof IRequestMiddleware) {
                $request = $middleware->request($request);
            } else {
                throw new \LogicException('Request middleware must implement \Dapr\Middleware\IRequestMiddleware');
            }
        }

        return $request;
    }

    protected function applyResponseMiddleware(ResponseInterface $response): ResponseInterface
    {
        foreach ($this->middleware->responseMiddleware as $middleware) {
            if ($middleware instanceof IResponseMiddleware) {
                $response = $middleware->response($response);
            } else {
                throw new \LogicException('Response middleware must implement \Dapr\Middleware\IResponseMiddleware');
            }
        }

        return $response;
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $response = $this->handleRequest($this->applyRequestMiddleware($request));
        } catch (NotFound) {
            return $this->applyResponseMiddleware($handler->handle($request));
        } catch (Throwable $exception) {
            $response = $this->psr17Factory
                ->createResponse(500)
                ->withBody($this->psr17Factory->createStream($this->serializer->asJson($exception)))
                ->withHeader('Content-Type', 'application/json');
            $this->logger->critical('Failed due to {exception}', ['exception' => $exception]);
        }

        if ($response->getStatusCode() === 404) {
            return $this->applyResponseMiddleware($handler->handle($request));
        }

        return $this->applyResponseMiddleware($response);
    }
}
