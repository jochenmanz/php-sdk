<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A route that matched a request, with its decoded path parameters.
 *
 * @internal
 */
final readonly class MatchedRoute
{
    /**
     * @param Closure(ServerRequestInterface, array<string, string>): ResponseInterface $target
     * @param array<string, string> $parameters
     */
    public function __construct(
        public Closure $target,
        public array $parameters,
    ) {}
}
