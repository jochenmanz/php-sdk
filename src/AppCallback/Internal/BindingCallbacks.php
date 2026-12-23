<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\CallbackRoute;
use Dapr\AppCallback\HandlerResolver;
use Dapr\Exceptions\TaskCancelled;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Serves input-binding callbacks from the Dapr sidecar: startup `OPTIONS` probes and event deliveries.
 *
 * Only `200` acknowledges an event. Any other status or handler exception (`500`) triggers the binding's resiliency
 * policy and reports the event as failed.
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
     * Responds to the sidecar's startup `OPTIONS` probe (`2xx`/`405` subscribes the binding; `404` leaves it unbound).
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
            throw $cancelled;
        } catch (Throwable $exception) {
            throw new CallbackFailed($exception);
        }

        return $result === null ? $this->responses->empty() : $this->responses->json($result);
    }
}
