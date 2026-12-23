<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @internal
 */
final readonly class MatchedRoute
{
    /**
     * @param string $route the path as registered, with its placeholders
     * @param Closure(ServerRequestInterface, array<string, string>): ResponseInterface $target
     * @param array<string, string> $parameters
     */
    public function __construct(
        public string $route,
        public Closure $target,
        public array $parameters,
    ) {}
}
