<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\AppCallback\Internal\ActorCallbacks;
use Dapr\AppCallback\Internal\BindingCallbacks;
use Dapr\AppCallback\Internal\CallbackFailed;
use Dapr\AppCallback\Internal\InvocationCallbacks;
use Dapr\AppCallback\Internal\JobCallbacks;
use Dapr\AppCallback\Internal\JsonResponses;
use Dapr\AppCallback\Internal\RouteTable;
use Dapr\AppCallback\Internal\TopicCallbacks;
use Dapr\AppCallback\Internal\WorkflowCallbacks;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Middleware\RequestMiddleware;
use Dapr\Middleware\ResponseMiddleware;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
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
 * PSR-15 request handler serving all inbound HTTP callbacks from the Dapr sidecar.
 *
 * Mount directly in plain PHP, or register routes from {@see self::routes()} in Symfony, Laravel, or another PSR-15
 * stack. Unmatched requests delegate to `$fallback` or return `404` (`405` with `Allow` when only the method differs).
 * Instances are stateless across requests and safe to reuse.
 *
 * Use {@see DaprAppBuilder} to construct one without a container.
 */
final class DaprAppHandler implements RequestHandlerInterface
{
    private readonly RouteTable $routes;

    private readonly JsonResponses $responses;

    /**
     * @param ReentrancyTokenContext|null $reentrancyTokenContext context shared with the outbound actor handler;
     *                                                            always cleared after each request
     *
     * @internal use {@see DaprAppBuilder}; framework bridges call this directly
     */
    // @mago-expect lint:excessive-parameter-list — the handler's collaborators; DaprAppBuilder is the intended entry point
    public function __construct(
        private readonly ActorRuntime $runtime,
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
        $topics = new TopicCallbacks($callbacks->topics(), $handlerResolver, $this->responses, $logger);
        $bindings = new BindingCallbacks($callbacks->bindings(), $handlerResolver, $this->responses);
        $jobs = new JobCallbacks($callbacks->jobs(), $handlerResolver, $this->responses, $logger);
        $invocations = new InvocationCallbacks($callbacks->invocations(), $handlerResolver, $this->responses, $logger);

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

        $registry = $callbacks->workflowRegistry();
        if ($registry !== null) {
            $workflows = new WorkflowCallbacks(
                new LocalExecutor($registry, $logger),
                $callbacks->workflowSecret(),
                $responseFactory,
                $streamFactory,
            );
            $this->routes->add(new CallbackRoute(['POST'], HttpExecutor::PATH), $workflows->execute(...));
        }

        $topics->register($this->routes);
        $bindings->register($this->routes);
        $invocations->register($this->routes);
        $registry?->handlers()->freeze();
    }

    /**
     * @return list<CallbackRoute>
     */
    public function routes(): array
    {
        return $this->routes->routes();
    }

    /**
     * @internal used by the actor worker when it has lost the sidecar's view of the actors
     */
    public function deactivateActors(): void
    {
        $this->runtime->deactivateIdleActors();
    }

    /**
     * Whether anything serves the route: a registered handler or the fallback.
     *
     * @internal used by the workers
     */
    public function serves(string $method, string $path): bool
    {
        return $this->fallback !== null || $this->routes->match($method, $path) !== null;
    }

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            try {
                /** @var array<array-key, RequestMiddleware> $requestMiddleware */
                $requestMiddleware = $this->middleware->requestMiddleware;
                foreach ($requestMiddleware as $middleware) {
                    $request = $this->asServerRequest($middleware->request($request));
                }
                $response = $this->dispatch($request);
            } catch (TaskCancelled $cancelled) {
                throw $cancelled;
            } catch (Throwable $exception) {
                $response = $this->errorResponse($exception);
            }

            $response = $this->propagateTraceHeaders($request, $response);
            /** @var array<array-key, ResponseMiddleware> $responseMiddleware */
            $responseMiddleware = $this->middleware->responseMiddleware;
            foreach ($responseMiddleware as $middleware) {
                try {
                    $response = $middleware->response($response);
                } catch (TaskCancelled $cancelled) {
                    throw $cancelled;
                } catch (Throwable $exception) {
                    $response = $this->propagateTraceHeaders($request, $this->failedResponse($exception));
                }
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

        return $this->responses->error(500, 'ERR_CALLBACK_FAILED', 'Callback failed');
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
