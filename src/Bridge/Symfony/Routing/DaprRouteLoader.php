<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Routing;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\Internal\RouteTable;
use Dapr\Bridge\Symfony\Controller\DaprCallbackController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Symfony matches routes in priority order, so callback routes receive descending priorities matching the handler's
 * table (literal paths before templates). Otherwise catch-all app routes like `/{page}` could shadow `/dapr/config`
 * or binding endpoints.
 *
 * Because Symfony percent-decodes paths before matching, an actor ID or job name containing `%2F` would gain a segment
 * and miss its route. Placeholders under sidecar-reserved prefixes (`/actors/`, `/job/`) therefore accept slashes; the
 * controller forwards the original encoded request to the handler, which remains authoritative. Application-defined
 * routes keep Symfony's default placeholder pattern so they cannot swallow sibling app routes.
 *
 * Literal segments containing braces, slashes, `%` pairs, or trailing whitespace are converted to regex-constrained
 * placeholders so Symfony neither treats them as placeholders/container parameters nor trims them. Names containing
 * `%2F` are still routed to the handler, which rejects split paths with `404`.
 */
final class DaprRouteLoader extends Loader
{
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
            [$path, $requirements, $utf8] = self::pathAndRequirements($callbackRoute->path);

            $routes->add(
                $name,
                new Route(
                    $path,
                    defaults: ['_controller' => DaprCallbackController::class],
                    requirements: $requirements,
                    options: $utf8 === null ? [] : ['utf8' => $utf8],
                    methods: $callbackRoute->methods,
                ),
                count($callbackRoutes) - $index,
            );
        }

        return $routes;
    }

    /**
     * @return array{string, array<string, string>, ?bool} decoded route path, placeholder requirements (slash-allowing
     *                                                       under sidecar prefixes, escaped literals otherwise), and
     *                                                       `utf8` option (`null` for pure ASCII literals)
     */
    private static function pathAndRequirements(string $path): array
    {
        $acceptsSlashes = RouteTable::isSidecarPath($path);

        // Symfony rejects duplicate variable names; avoid colliding with existing route placeholders.
        $found = [];
        preg_match_all('/\{(\w+)\}/', $path, $found);
        $taken = array_fill_keys($found[1], true);

        // Routers may force `utf8` mode, altering `\xNN` semantics; declare mode explicitly for non-ASCII literals.
        // Invalid UTF-8 can only be matched bytewise.
        $validUtf8 = preg_match('//u', rawurldecode($path)) === 1;
        $utf8 = null;

        $segments = [];
        $requirements = [];
        $placeholder = [];
        foreach (explode('/', $path) as $index => $segment) {
            if (preg_match('/^\{(\w+)\}$/', $segment, $placeholder) === 1) {
                $segments[] = $segment;
                if ($acceptsSlashes) {
                    $requirements[$placeholder[1]] = '.+';
                }

                continue;
            }

            $literal = rawurldecode($segment);
            if (!self::needsPlaceholder($literal)) {
                $segments[] = $literal;

                continue;
            }

            $number = $index;
            while (array_key_exists("_dapr_literal_{$number}", $taken)) {
                ++$number;
            }

            $name = "_dapr_literal_{$number}";
            $taken[$name] = true;
            $segments[] = '{' . $name . '}';
            if (preg_match('/[\x80-\xFF]/', $literal) === 1) {
                $utf8 = $validUtf8;
            }

            // The group keeps a trailing `$` of the literal from being read as an anchor and stripped.
            $escaped = $validUtf8 ? self::escapeCodePoints($literal) : self::escapeBytes($literal);
            $requirements[$name] = "(?:{$escaped})";
        }

        return [implode('/', $segments), $requirements, $utf8];
    }

    /**
     * Quotes a UTF-8 literal for a requirement of a `utf8` route. `%` and non-printable characters are written as hex
     * escapes: the router resolves `%name%` pairs in requirements too, and raw high bytes need the `utf8` option.
     */
    private static function escapeCodePoints(string $literal): string
    {
        return (string) preg_replace_callback(
            '/[%\x00-\x1F\x7F]|[^\x00-\x7F]/u',
            static fn(array $char): string => sprintf('\x{%X}', mb_ord($char[0], 'UTF-8')),
            preg_quote($literal, '/'),
        );
    }

    private static function escapeBytes(string $literal): string
    {
        return (string) preg_replace_callback(
            '/[%\x00-\x1F\x7F-\xFF]/',
            static fn(array $byte): string => sprintf('\x%02X', ord($byte[0])),
            preg_quote($literal, '/'),
        );
    }

    private static function needsPlaceholder(string $literal): bool
    {
        // Bytes beyond printable ASCII would need the route's `utf8` option, which makes invalid UTF-8 unmatchable.
        return preg_match('/[{}\/%]|[^\x20-\x7E]/', $literal) === 1 || trim($literal) !== $literal;
    }

    #[\Override]
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === 'dapr';
    }
}
