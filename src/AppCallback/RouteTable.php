<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The handler's routing table: exact segment matching, literal routes before templated ones.
 *
 * Built once when the handler is constructed. Path parameters are percent-decoded once, and a trailing slash or an
 * empty segment never matches.
 *
 * @internal
 */
final class RouteTable
{
    private const array RESERVED_PATHS = ['/dapr/config', '/dapr/subscribe', '/dapr/workflow/work-item', '/healthz'];

    private const array RESERVED_PREFIXES = ['/actors/', '/job/'];

    /** @var list<array{route: CallbackRoute, template: RouteTemplate, target: Closure(ServerRequestInterface, array<string, string>): ResponseInterface}> */
    private array $entries = [];

    /** @var array<string, true> */
    private array $taken = [];

    /**
     * @param Closure(ServerRequestInterface, array<string, string>): ResponseInterface $target
     *
     * @throws InvalidArgumentException when the template is malformed or the method and path are already taken
     */
    public function add(CallbackRoute $route, Closure $target): void
    {
        if ($route->methods === []) {
            throw new InvalidArgumentException("Route '{$route->path}' needs at least one HTTP method");
        }

        $template = new RouteTemplate($route->path);
        foreach ($route->methods as $method) {
            if (array_key_exists("{$method} {$template->pattern}", $this->taken)) {
                throw new InvalidArgumentException("A handler for {$method} {$route->path} is already registered");
            }
        }

        foreach ($route->methods as $method) {
            $this->taken["{$method} {$template->pattern}"] = true;
        }

        $this->entries[] = ['route' => $route, 'template' => $template, 'target' => $target];
        usort(
            $this->entries,
            static fn(array $a, array $b): int => $a['template']->specificity <=> $b['template']->specificity,
        );
    }

    /**
     * @param Closure(ServerRequestInterface, array<string, string>): ResponseInterface $target
     *
     * @throws InvalidArgumentException when the path is reserved, malformed or already taken
     */
    public function addUserRoute(CallbackRoute $route, Closure $target): void
    {
        if (self::isReserved($route->path)) {
            throw new InvalidArgumentException("Path {$route->path} is reserved for Dapr callbacks");
        }

        $this->add($route, $target);
    }

    public function match(string $method, string $path): ?MatchedRoute
    {
        $requested = RouteTemplate::splitRequestPath($path);
        if ($requested === null) {
            return null;
        }

        foreach ($this->entries as $entry) {
            if (!in_array($method, $entry['route']->methods, true)) {
                continue;
            }

            $parameters = $entry['template']->bind($requested);
            if ($parameters !== null) {
                return new MatchedRoute($entry['target'], $parameters);
            }
        }

        return null;
    }

    /**
     * @return list<string> methods of every route that owns the path; empty when no route does
     */
    public function allowedMethods(string $path): array
    {
        $requested = RouteTemplate::splitRequestPath($path);
        if ($requested === null) {
            return [];
        }

        $owners = array_filter(
            $this->entries,
            static fn(array $entry): bool => $entry['template']->bind($requested) !== null,
        );

        return array_values(array_unique(array_merge(...array_map(
            static fn(array $entry): array => $entry['route']->methods,
            $owners,
        ))));
    }

    /**
     * @return list<CallbackRoute>
     */
    public function routes(): array
    {
        return array_map(static fn(array $entry): CallbackRoute => $entry['route'], $this->entries);
    }

    /**
     * Whether the path lies under a prefix the handler reserves for the sidecar's own callbacks. The framework bridges
     * let the placeholders of these paths accept slashes, because no application route can live there.
     */
    public static function isSidecarPath(string $path): bool
    {
        return array_any(self::RESERVED_PREFIXES, static fn(string $prefix): bool => str_starts_with($path, $prefix));
    }

    private static function isReserved(string $path): bool
    {
        // Dispatch compares literal segments after percent-decoding, so `/%6Aob/x` is `/job/x`: check that spelling too
        $decoded = implode('/', array_map(rawurldecode(...), explode('/', $path)));

        return array_any(
            [$path, $decoded],
            static fn(string $spelling): bool => (
                in_array($spelling, self::RESERVED_PATHS, true) || self::isSidecarPath($spelling)
            ),
        );
    }
}
