<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Exceptions\Http\MalformedPayload;
use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\Exceptions\TaskCancelled;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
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
        private LoggerInterface $logger,
    ) {}

    /**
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
     * @param array<string, string> $parameters
     *
     * @throws MalformedRequest when the body does not fit the class the handler reads it as
     * @throws CallbackFailed when the handler throws or resolves to something that cannot handle the call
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
            throw $cancelled;
        } catch (MalformedPayload $malformed) {
            // Normally the caller's mistake. The reason names classes of the app and may be a bug in one of them, so it
            // goes to the log and not into the answer
            $this->logger->warning('Refusing a call of {method}: {message}', [
                'method' => $invocation->method,
                'message' => $malformed->getMessage(),
                'exception' => $malformed,
            ]);
            throw new MalformedRequest('The request body does not have the expected form', previous: $malformed);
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
