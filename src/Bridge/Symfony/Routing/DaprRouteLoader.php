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
 *
 * The same decoding applies to the literal segments: the default route of a subscription holds the `rawurlencode`d
 * pubsub and topic names, and the matcher compares them with the decoded path. Symfony would misread some decoded
 * literals, so these become a placeholder whose requirement is the escaped literal: braces would start a placeholder,
 * a slash would add a segment, trailing whitespace is trimmed from a route path, and `%` pairs are resolved as
 * container parameters by the router. A name with `%2F` is thereby routed whether or not the sidecar sends it
 * encoded, and the handler answers the split path with its own 404.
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
     * @return array{string, array<string, string>, ?bool} the path with decoded literals, the requirements of its
     *                                                       placeholders (slash-accepting ones under a sidecar prefix,
     *                                                       and the escaped literals that cannot stand in the path as
     *                                                       they are), and the route's `utf8` option: null unless a
     *                                                       literal has bytes beyond ASCII
     */
    private static function pathAndRequirements(string $path): array
    {
        $acceptsSlashes = array_any(self::SIDECAR_PREFIXES, static fn(string $prefix): bool => str_starts_with(
            $path,
            $prefix,
        ));

        // Symfony rejects a variable name used twice, so a generated name must avoid the route's own placeholders.
        $found = [];
        preg_match_all('/\{(\w+)\}/', $path, $found);
        $taken = array_fill_keys($found[1], true);

        // A router may force `utf8` on its routes, which changes what a requirement's `\xNN` means, so a route with
        // non-ASCII literals states its mode. Invalid UTF-8 can only be matched bytewise.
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

    /**
     * Quotes a literal that is not valid UTF-8 for a requirement of a route that is not `utf8`.
     */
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
