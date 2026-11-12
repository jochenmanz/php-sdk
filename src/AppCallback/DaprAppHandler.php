<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\HealthCheck;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\exceptions\Http\MalformedRequest;
use Dapr\exceptions\Http\NotFound;
use Dapr\exceptions\Http\Unauthorized;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Middleware\IRequestMiddleware;
use Dapr\Middleware\IResponseMiddleware;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Answers the HTTP calls the Dapr sidecar makes to the app, as one PSR-15 request handler.
 *
 * Hosts mount it directly (plain PHP), or route the paths from {@see self::routes()} to it (Symfony, Laravel, any
 * other PSR-15 stack). A request it does not own goes to the fallback handler, or answers 404 (405 with `Allow` when
 * only the method is wrong). The instance is reusable across requests: the routing table is built once, and no
 * per-request state outlives {@see self::handle()}.
 *
 * Use {@see DaprAppBuilder} to assemble one without a container.
 */
class DaprAppHandler implements RequestHandlerInterface
{
    private readonly RouteTable $routes;

    private readonly JsonResponses $responses;

    /**
     * @param AppCallbacks $callbacks topic, binding and job registrations
     * @param HandlerResolver $handlerResolver resolves string handler identifiers on first dispatch
     * @param RequestHandlerInterface|null $fallback serves every request this handler does not own
     * @param ReentrancyTokenContext|null $reentrancyTokenContext the context shared with the outbound actor handler;
     *                                                            cleared after every request, even a failed one
     */
    // @mago-expect lint:excessive-parameter-list — the handler's collaborators; DaprAppBuilder is the intended entry point
    public function __construct(
        ActorRuntime $runtime,
        ActorConfig $actorConfig,
        HealthCheck $healthCheck,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
        private readonly LoggerInterface $logger,
        private readonly HttpMiddlewareConfiguration $middleware,
        AppCallbacks $callbacks,
        HandlerResolver $handlerResolver,
        private readonly ?RequestHandlerInterface $fallback = null,
        private readonly ?ReentrancyTokenContext $reentrancyTokenContext = null,
    ) {
        $this->responses = new JsonResponses($responseFactory, $streamFactory);
        $actors = new ActorCallbacks($runtime, $actorConfig, $healthCheck, $this->responses);
        $registrations = $callbacks->topics();
        $topics = new TopicCallbacks($registrations, $handlerResolver, $this->responses, $logger);
        $bindings = new BindingCallbacks($callbacks->bindings(), $handlerResolver, $this->responses);
        $jobs = new JobCallbacks($callbacks->jobs(), $handlerResolver, $this->responses, $logger);

        $this->routes = new RouteTable();
        $this->routes->add(new CallbackRoute(['GET'], '/dapr/config'), $actors->config(...));
        $this->routes->add(new CallbackRoute(['GET'], '/healthz'), $actors->health(...));
        $this->routes->add(new CallbackRoute(['GET'], '/dapr/subscribe'), $topics->discover(...));
        $this->routes->add(new CallbackRoute(['DELETE'], '/actors/{actorType}/{actorId}'), $actors->deactivate(...));
        $this->routes->add(
            new CallbackRoute(['PUT'], '/actors/{actorType}/{actorId}/method/{method}'),
            $actors->method(...),
        );
        $this->routes->add(
            new CallbackRoute(['PUT'], '/actors/{actorType}/{actorId}/method/timer/{name}'),
            $actors->timer(...),
        );
        $this->routes->add(
            new CallbackRoute(['PUT'], '/actors/{actorType}/{actorId}/method/remind/{name}'),
            $actors->reminder(...),
        );
        $this->routes->add(new CallbackRoute(['POST'], '/job/{name}'), $jobs->trigger(...));

        foreach ($registrations as $registration) {
            if ($registration->handler === null) {
                continue;
            }

            $this->routes->addUserRoute(
                new CallbackRoute(['POST'], $registration->subscription->route),
                static fn(ServerRequestInterface $request): ResponseInterface => $topics->deliver(
                    $request,
                    $registration,
                ),
            );
        }

        $bindings->register($this->routes);
    }

    /**
     * The routes this handler serves, literal paths before templated ones.
     *
     * @return list<CallbackRoute>
     */
    public function routes(): array
    {
        return $this->routes->routes();
    }

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            try {
                /** @var array<array-key, IRequestMiddleware> $requestMiddleware */
                $requestMiddleware = $this->middleware->requestMiddleware;
                foreach ($requestMiddleware as $middleware) {
                    $request = $this->asServerRequest($middleware->request($request));
                }
                $response = $this->dispatch($request);
            } catch (Throwable $exception) {
                $response = $this->errorResponse($exception);
            }

            $response = $this->propagateTraceHeaders($request, $response);
            /** @var array<array-key, IResponseMiddleware> $responseMiddleware */
            $responseMiddleware = $this->middleware->responseMiddleware;
            foreach ($responseMiddleware as $middleware) {
                $response = $middleware->response($response);
            }

            return $response;
        } finally {
            $this->reentrancyTokenContext?->clearToken();
        }
    }

    private function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        $match = $this->routes->match($request->getMethod(), $path);
        if ($match !== null) {
            return ($match->target)($request, $match->parameters);
        }

        if ($this->fallback !== null) {
            return $this->fallback->handle($request);
        }

        $allowed = $this->routes->allowedMethods($path);
        if ($allowed === []) {
            return $this->responses->error(404, 'ERR_NOT_FOUND', "No route for {$path}");
        }

        return $this->responses->error(
            405,
            'ERR_METHOD_NOT_ALLOWED',
            "{$request->getMethod()} is not allowed for {$path}",
            ['Allow' => implode(', ', $allowed)],
        );
    }

    private function errorResponse(Throwable $exception): ResponseInterface
    {
        return match (true) {
            $exception instanceof CallbackFailed => $this->failedResponse($exception->cause()),
            $exception instanceof Unauthorized => $this->responses->error(401, 'ERR_UNAUTHORIZED', 'Unauthorized'),
            $exception instanceof NotFound => $this->responses->error(404, 'ERR_NOT_FOUND', $exception->getMessage()),
            $exception instanceof MalformedRequest => $this->responses->error(
                400,
                'ERR_MALFORMED_REQUEST',
                $exception->getMessage(),
            ),
            default => $this->failedResponse($exception),
        };
    }

    private function failedResponse(Throwable $exception): ResponseInterface
    {
        $this->logger->error('Dapr callback failed: {message}', [
            'message' => $exception->getMessage(),
            'exception' => $exception,
        ]);

        return $this->responses->error(500, 'ERR_CALLBACK_FAILED', $exception->getMessage());
    }

    private function asServerRequest(RequestInterface $request): ServerRequestInterface
    {
        return $request instanceof ServerRequestInterface
            ? $request
            : throw new LogicException('Request middleware must return a ServerRequestInterface');
    }

    private function propagateTraceHeaders(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        // @mago-expect analysis:mixed-assignment — request attributes are untyped; they are cast to string below
        $traceParent = $request->getAttribute(Tracing::TRACE_PARENT_KEY);
        if ($traceParent === null) {
            return $response;
        }

        $response = $response->withHeader('traceparent', (string) $traceParent);
        // @mago-expect analysis:mixed-assignment — request attributes are untyped; they are cast to string below
        $traceState = $request->getAttribute(Tracing::TRACE_STATE_KEY);

        return $traceState === null ? $response : $response->withHeader('tracestate', (string) $traceState);
    }
}
