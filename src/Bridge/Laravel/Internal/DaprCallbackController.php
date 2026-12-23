<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Forwards every route that `DaprServiceProvider` registers to {@see DaprAppHandler}.
 *
 * It is a class, not a closure, so `php artisan route:cache` can serialize the routes. The handler matches the path
 * itself, so the route parameters Laravel extracted are not needed.
 *
 * @internal
 */
final readonly class DaprCallbackController
{
    public function __construct(
        private DaprAppHandler $handler,
        private HttpFoundationPsr7Converter $converter,
    ) {}

    public function __invoke(Request $request): Response
    {
        return $this->converter->toHttpFoundationResponse($this->handler->handle($this->converter->toPsrRequest(
            $request,
        )));
    }
}
