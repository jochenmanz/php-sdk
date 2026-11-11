<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Routing;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Symfony\Controller\DaprCallbackController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Turns the routes of {@see DaprAppHandler} into Symfony routes that all target {@see DaprCallbackController}.
 *
 * Import it from the application's routing configuration: `$routes->import('.', 'dapr');`.
 *
 * Symfony takes the first route that matches, so the routes get descending priorities that keep the handler's order,
 * literal paths before templated ones. Without them an application route such as `/{page}` could shadow
 * `/dapr/config`, or a binding's route.
 *
 * Symfony percent-decodes the path before it matches, so an actor ID or job name with `%2F` would gain a segment and
 * miss its route. The placeholders of the paths under `/actors/` and `/job/`, which the handler reserves for the
 * sidecar, therefore accept slashes. That is safe because the controller hands the original request to the handler,
 * which matches its own table against the encoded path and is the authority on what it owns. Placeholders of
 * application-defined routes keep Symfony's default, so such a route cannot swallow an application route that shares
 * its prefix.
 */
final class DaprRouteLoader extends Loader
{
    /** The path prefixes that `Dapr\AppCallback\RouteTable` reserves for the sidecar's own callbacks. */
    private const array SIDECAR_PREFIXES = ['/actors/', '/job/'];

    public function __construct(
        private readonly DaprAppHandler $handler,
    ) {
        parent::__construct();
    }

    #[\Override]
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        $callbackRoutes = $this->handler->routes();

        foreach ($callbackRoutes as $index => $callbackRoute) {
            $name = 'dapr_' . strtolower(implode('_', $callbackRoute->methods)) . '_' . $index;

            $routes->add(
                $name,
                new Route(
                    $callbackRoute->path,
                    defaults: ['_controller' => DaprCallbackController::class],
                    requirements: self::requirements($callbackRoute->path),
                    methods: $callbackRoute->methods,
                ),
                count($callbackRoutes) - $index,
            );
        }

        return $routes;
    }

    /**
     * @return array<string, string> a requirement that admits slashes for each placeholder of a sidecar path
     */
    private static function requirements(string $path): array
    {
        if (!array_any(self::SIDECAR_PREFIXES, static fn(string $prefix): bool => str_starts_with($path, $prefix))) {
            return [];
        }

        $placeholders = [];
        preg_match_all('/\{(\w+)\}/', $path, $placeholders);

        return array_fill_keys($placeholders[1], '.+');
    }

    #[\Override]
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === 'dapr';
    }
}
