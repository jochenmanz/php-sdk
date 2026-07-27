<?php

declare(strict_types=1);

namespace Dapr;

use Dapr\Deserialization\IDeserializer;
use Dapr\Deserialization\InvokerParameterResolver;
use Dapr\exceptions\Http\NotFound;
use Dapr\Http\SapiEmitter;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Middleware\IRequestMiddleware;
use Dapr\Middleware\IResponseMiddleware;
use Dapr\Routes\ActorRouteHandler;
use Dapr\Routes\ConfigRouteHandler;
use Dapr\Routes\HealthRouteHandler;
use Dapr\Routes\SubscriptionRouteHandler;
use Dapr\Serialization\ISerializer;
use DI\ContainerBuilder;
use DI\DependencyException;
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
// @mago-expect lint:cyclomatic-complexity — Slim-style app facade; refactor incrementally
// @mago-expect lint:kan-defect — follows from cyclomatic complexity
// @mago-expect lint:too-many-methods — frameworkless router + request handling
class App implements MiddlewareInterface
{
    private bool $routesRegistered = false;

    private null|SapiEmitter $emitter = null;

    /**
     * @param ContainerInterface $container Used only by Invoker for route callback DI
     * @param ISerializer $serializer
     * @param IDeserializer $deserializer
     * @param HttpFactory $psr17Factory
     * @param LoggerInterface $logger
     * @param RouteCollector $routeCollector
     * @param HttpMiddlewareConfiguration $middleware
     * @param ActorRouteHandler $actorRouteHandler
     * @param ConfigRouteHandler $configRouteHandler
     * @param HealthRouteHandler $healthRouteHandler
     * @param SubscriptionRouteHandler $subscriptionRouteHandler
     */
    // @mago-expect lint:excessive-parameter-list — DI wiring constructor
    public function __construct(
        private ContainerInterface $container,
        private ISerializer $serializer,
        private IDeserializer $deserializer,
        private HttpFactory $psr17Factory,
        private LoggerInterface $logger,
        private RouteCollector $routeCollector,
        private HttpMiddlewareConfiguration $middleware,
        private ActorRouteHandler $actorRouteHandler,
        private ConfigRouteHandler $configRouteHandler,
        private HealthRouteHandler $healthRouteHandler,
        private SubscriptionRouteHandler $subscriptionRouteHandler,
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
            $builder->addDefinitions(__DIR__ . '/config.php');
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

        $this->routeCollector->addRoute(
            'DELETE',
            '/actors/{actorType}/{actorId}',
            [$this->actorRouteHandler, 'deactivate'],
        );
        $this->routeCollector->addRoute(
            'PUT',
            '/actors/{actorType}/{actorId}/method/{methodName}[/{reminderName}]',
            $this->actorRouteHandler,
        );
        $this->routeCollector->addRoute('GET', '/dapr/config', $this->configRouteHandler);
        $this->routeCollector->addRoute('GET', '/healthz', $this->healthRouteHandler);
        $this->routeCollector->addRoute('GET', '/dapr/subscribe', $this->subscriptionRouteHandler);

        $this->routesRegistered = true;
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
                $response = $this->run($request, $callback, $parameters);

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
     * @param RequestInterface $request The current HTTP request
     * @param callable $callback
     * @param array $parameters Explicit parameters to pass to the callback
     *
     * @return mixed
     * @throws InvocationException
     * @throws NotCallableException
     * @throws NotEnoughParametersException
     */
    public function run(RequestInterface $request, callable $callback, array $parameters = []): mixed
    {
        $resolvers = [
            new InvokerParameterResolver($this->deserializer, $request),
            new AssociativeArrayResolver(),
            new TypeHintResolver(),
            new TypeHintContainerResolver($this->container),
            new DefaultValueResolver(),
        ];

        $invoker = new Invoker(new ResolverChain($resolvers), $this->container);

        return $invoker->call($callback, $parameters);
    }

    private function applyRequestMiddleware(RequestInterface $request): RequestInterface
    {
        foreach ($this->middleware->requestMiddleware as $middleware) {
            if (!$middleware instanceof IRequestMiddleware) {
                throw new \LogicException('Request middleware must implement \Dapr\Middleware\IRequestMiddleware');
            }

            $request = $middleware->request($request);
        }

        return $request;
    }

    private function applyResponseMiddleware(ResponseInterface $response): ResponseInterface
    {
        foreach ($this->middleware->responseMiddleware as $middleware) {
            if (!$middleware instanceof IResponseMiddleware) {
                throw new \LogicException('Response middleware must implement \Dapr\Middleware\IResponseMiddleware');
            }

            $response = $middleware->response($response);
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
