<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Routing;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Laravel\Controller\DaprCallbackController;
use Illuminate\Routing\Router;

/**
 * Registers the routes of {@see DaprAppHandler} on the Laravel router, all targeting {@see DaprCallbackController}.
 *
 * The routes are not in the `web` group, so its `VerifyCsrfToken` does not refuse the sidecar's POSTs. The caller
 * registers them before the application's own route files load. Laravel takes the first route that matches, so an
 * application route such as `/{page}` cannot shadow `/healthz` or a binding.
 *
 * Laravel matches the percent-decoded path, so an actor ID or job name with `%2F` would gain a segment and miss its
 * route. The placeholders of the paths under `/actors/` and `/job/`, which the handler reserves for the sidecar,
 * therefore accept slashes. That is safe because the controller hands the original request to the handler, which
 * matches its own table against the encoded path and is the authority on what it owns. Placeholders of
 * application-defined routes keep Laravel's default, so such a route cannot swallow an application route that shares
 * its prefix. The literal segments are registered decoded for the same reason: the default route of a subscription
 * holds the `rawurlencode`d pubsub and topic names.
 */
final readonly class DaprRouteRegistrar
{
    /** The path prefixes that `Dapr\AppCallback\RouteTable` reserves for the sidecar's own callbacks. */
    private const array SIDECAR_PREFIXES = ['/actors/', '/job/'];

    /**
     * @param list<string> $middleware applied to every route; `dapr.routes.middleware`
     */
    public function __construct(
        private DaprAppHandler $handler,
        private array $middleware = [],
    ) {}

    public function register(Router $router): void
    {
        foreach ($this->handler->routes() as $index => $callbackRoute) {
            $router
                ->match($callbackRoute->methods, self::uri($callbackRoute->path), DaprCallbackController::class)
                ->where(self::slashAcceptingPlaceholders($callbackRoute->path))
                ->middleware($this->middleware)
                ->name("dapr.callback.{$index}");
        }
    }

    private static function uri(string $path): string
    {
        return implode('/', array_map(
            static fn(string $segment): string => preg_match('/^\{\w+\}$/', $segment) === 1
                ? $segment
                : rawurldecode($segment),
            explode('/', $path),
        ));
    }

    /**
     * @return array<string, string> a constraint that admits slashes for each placeholder of a sidecar path
     */
    private static function slashAcceptingPlaceholders(string $path): array
    {
        if (!array_any(self::SIDECAR_PREFIXES, static fn(string $prefix): bool => str_starts_with($path, $prefix))) {
            return [];
        }

        $placeholders = [];
        preg_match_all('/\{(\w+)\}/', $path, $placeholders);

        return array_fill_keys($placeholders[1], '.+');
    }
}
