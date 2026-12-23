<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Internal;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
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
