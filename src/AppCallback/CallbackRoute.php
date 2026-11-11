<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * One HTTP route the app handler serves.
 *
 * The path uses `{name}` for placeholders that fill a whole path segment. Symfony and Laravel read the same syntax, so
 * a bridge can register routes straight from {@see DaprAppHandler::routes()}.
 */
final readonly class CallbackRoute
{
    /**
     * @param list<string> $methods upper-case HTTP methods
     * @param string $path path template, for example `/actors/{actorType}/{actorId}`
     */
    public function __construct(
        public array $methods,
        public string $path,
    ) {}
}
