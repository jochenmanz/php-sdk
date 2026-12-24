<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\AppCallback\Internal\ActorCallbacks;
use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\AppCallback\Internal\AppToken;
use Dapr\AppCallback\Internal\BindingCallbacks;
use Dapr\AppCallback\Internal\CallbackFailed;
use Dapr\AppCallback\Internal\CallbackRoute;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\AppCallback\Internal\InvocationCallbacks;
use Dapr\AppCallback\Internal\JobCallbacks;
use Dapr\AppCallback\Internal\JsonResponses;
use Dapr\AppCallback\Internal\RouteTable;
use Dapr\AppCallback\Internal\TopicCallbacks;
use Dapr\AppCallback\Internal\WorkflowCallbacks;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Exceptions\Internal\MalformedRequest;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Exceptions\Internal\Unauthorized;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tracing\Internal\TracedCallback;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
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
 * Build one with {@see DaprAppBuilder}; the Symfony bundle and the Laravel provider register one as a service.
 */
final class DaprAppHandler implements RequestHandlerInterface
{
    private readonly RouteTable $routes;

    private readonly ReentrancyTokenContext $reentrancy;

    /**
     * @internal use {@see DaprAppBuilder}; only the framework bridges call this directly
     *
     * @param DaprClient $client the one that the actors use: a call that comes back to an actor must carry the token of the
     *                           request, or it waits for itself
     */
    // @mago-expect lint:excessive-parameter-list — the handler's collaborators, which DaprAppBuilder provides
    public function __construct(
        private readonly ActorRuntime $runtime,
        ActorConfig $actorConfig,
        HealthCheck $healthCheck,
        private readonly LoggerInterface $logger,
        AppCallbacks $callbacks,
        HandlerResolver $handlerResolver,
        DaprClient $client,
        private readonly ?RequestHandlerInterface $fallback = null,
    ) {
        $this->reentrancy = $client->reentrancy;
        $actors = new ActorCallbacks($runtime, $actorConfig, $healthCheck, $client->reentrancy);
        $topics = new TopicCallbacks($callbacks->topics(), $handlerResolver, $logger);
        $bindings = new BindingCallbacks($callbacks->bindings(), $handlerResolver);
        $jobs = new JobCallbacks($callbacks->jobs(), $handlerResolver, $logger);
        $invocations = new InvocationCallbacks($callbacks->invocations(), $handlerResolver, $logger);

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
            $workflows = new WorkflowCallbacks(new LocalExecutor($registry, $logger), $callbacks->workflowSecret());
            $this->routes->add(new CallbackRoute(['POST'], HttpExecutor::PATH), $workflows->execute(...));
        }

        $topics->register($this->routes);
        $bindings->register($this->routes);
        $invocations->register($this->routes);
        $registry?->handlers()->freeze();
    }

    /**
     * @internal the framework bridges register these
     *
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
        return TracedCallback::serve($request, $this->routes, $this->answer(...));
    }

    private function answer(ServerRequestInterface $request): ResponseInterface
    {
        $this->reentrancy->setToken($request->getHeader('Dapr-Reentrancy-Id'));
        try {
            AppToken::check($request, $this->logger);
            $response = $this->dispatch($request);
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $exception) {
            $response = $this->errorResponse($exception);
        } finally {
            $this->reentrancy->clearToken();
        }

        return self::complete($request, $response);
    }

    /**
     * Repeats the headers of the request that Dapr wants back, and names the default content type.
     */
    private static function complete(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $repeated = [
            'Dapr-Reentrancy-Id',
            ...($request->hasHeader('traceparent') ? ['traceparent', 'tracestate'] : []),
        ];
        foreach ($repeated as $name) {
            if ($request->hasHeader($name)) {
                $response = $response->withHeader($name, $request->getHeader($name));
            }
        }

        return $response->hasHeader('Content-Type')
            ? $response
            : $response->withHeader('Content-Type', 'application/json');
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
            return JsonResponses::error(404, 'ERR_NOT_FOUND', "No route for {$path}");
        }

        return JsonResponses::error(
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
            $exception instanceof Unauthorized => JsonResponses::error(401, 'ERR_UNAUTHORIZED', 'Unauthorized'),
            $exception instanceof NotFound => JsonResponses::error(404, 'ERR_NOT_FOUND', $exception->getMessage()),
            $exception instanceof MalformedRequest => JsonResponses::error(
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

        return JsonResponses::error(500, 'ERR_CALLBACK_FAILED', 'Callback failed');
    }
}
