<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Exceptions\TaskCancelled;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * The input-binding callbacks of the Dapr sidecar: the startup probe and the events.
 *
 * Exactly `200` acknowledges an event. Any other status, or a throwing handler (`500`), makes the sidecar apply the
 * binding's resiliency policy and report the event as failed.
 *
 * @internal
 */
final readonly class BindingCallbacks
{
    /**
     * @param list<BindingRegistration> $bindings
     */
    public function __construct(
        private array $bindings,
        private HandlerResolver $resolver,
        private JsonResponses $responses,
    ) {}

    /**
     * Adds the probe and the event route of every binding to the table.
     *
     * @throws InvalidArgumentException when a route is reserved, malformed or already taken
     */
    public function register(RouteTable $routes): void
    {
        foreach ($this->bindings as $binding) {
            $routes->addUserRoute(new CallbackRoute(['OPTIONS'], $binding->route), $this->probe(...));
            $routes->addUserRoute(
                new CallbackRoute(['POST'], $binding->route),
                fn(ServerRequestInterface $request): ResponseInterface => $this->deliver($request, $binding),
            );
        }
    }

    /**
     * Answers the `OPTIONS` probe the sidecar sends at startup. A `2xx` (or `405`) subscribes the binding, `404`
     * leaves it unbound.
     */
    private function probe(): ResponseInterface
    {
        return $this->responses->empty();
    }

    /**
     * @throws CallbackFailed when the handler throws or resolves to something that cannot handle the event
     */
    private function deliver(ServerRequestInterface $request, BindingRegistration $binding): ResponseInterface
    {
        $body = (string) $request->getBody();
        $contentType = $request->getHeaderLine('Content-Type');
        $event = new BindingEvent(
            $binding->name,
            RequestBody::jsonOrRaw($body),
            $body,
            $contentType === '' ? null : $contentType,
            RequestHeaders::metadata($request),
        );

        try {
            // @mago-expect analysis:mixed-assignment — the binding's response is whatever the app returns
            $result = $binding->dispatch($this->resolver, $event);
        } catch (TaskCancelled $cancelled) {
            // The caller's own decision, not a failure of the callback: it passes through unchanged
            throw $cancelled;
        } catch (Throwable $exception) {
            throw new CallbackFailed($exception);
        }

        return $result === null ? $this->responses->empty() : $this->responses->json($result);
    }
}
