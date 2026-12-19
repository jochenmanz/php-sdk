<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Exceptions\TaskCancelled;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * The methods this app serves for service invocation. The sidecar forwards `/v1.0/invoke/{app}/method/{name}` to
 * `/{name}` with the caller's HTTP method, headers, query and body.
 *
 * @internal
 */
final readonly class InvocationCallbacks
{
    /**
     * @param list<InvocationRegistration> $invocations
     */
    public function __construct(
        private array $invocations,
        private HandlerResolver $resolver,
        private JsonResponses $responses,
    ) {}

    /**
     * Adds the route of every registered method to the table.
     *
     * @throws InvalidArgumentException when a route is reserved, malformed or already taken
     */
    public function register(RouteTable $routes): void
    {
        foreach ($this->invocations as $invocation) {
            $routes->addUserRoute(new CallbackRoute($invocation->httpMethods, $invocation->route()), fn(
                ServerRequestInterface $request,
                array $parameters,
            ): ResponseInterface => $this->deliver($request, $invocation, $parameters));
        }
    }

    /**
     * @throws CallbackFailed when the handler throws or resolves to something that cannot handle the call
     */
    /**
     * @param array<string, string> $parameters
     */
    private function deliver(
        ServerRequestInterface $request,
        InvocationRegistration $invocation,
        array $parameters,
    ): ResponseInterface {
        $body = (string) $request->getBody();
        $contentType = $request->getHeaderLine('Content-Type');
        $event = new InvocationEvent(
            $invocation->method,
            $request->getMethod(),
            RequestBody::jsonOrRaw($body),
            $body,
            $contentType === '' ? null : $contentType,
            RequestHeaders::metadata($request),
            $request->getQueryParams(),
            $parameters,
        );

        try {
            // @mago-expect analysis:mixed-assignment — the method's result is whatever the app returns
            $result = $invocation->dispatch($this->resolver, $event);
        } catch (TaskCancelled $cancelled) {
            // The caller's own decision, not a failure of the callback: it passes through unchanged
            throw $cancelled;
        } catch (Throwable $exception) {
            throw new CallbackFailed($exception);
        }

        return match (true) {
            $result === null => $this->responses->empty(),
            $result instanceof ResponseInterface => $result,
            default => $this->responses->json($result),
        };
    }
}
