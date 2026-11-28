<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/** @internal */
final class TokenRequestOptions
{
    private const string HEADER = 'dapr-api-token';
    private const array PRIVATE_OPTIONS = ['allow_redirects' => false, 'debug' => false];

    public static function client(#[\SensitiveParameter] array $config, #[\SensitiveParameter] ?string $token): Client
    {
        $config = self::configure($config, $token);
        $customHandler = ($config['handler'] ?? null) !== null;
        if ($customHandler) {
            $config['handler'] = self::guard($config['handler']);
        }
        // @mago-expect analysis:less-specific-nested-argument-type — Guzzle config is intentionally passed through from the public array parameter.
        $client = new Client($config);
        // Let Guzzle apply connection limits and transport sharing when it creates the default stack.
        if (!$customHandler) {
            self::guardDefaultStack($client->getConfig('handler'));
        }

        return $client;
    }

    private static function guardDefaultStack(mixed $handler): void
    {
        assert($handler instanceof HandlerStack, 'Guzzle creates a HandlerStack when no handler is configured.');
        $handler->unshift(self::middleware(...), 'dapr_token_options');
    }

    private static function configure(
        #[\SensitiveParameter]
        array $config,
        #[\SensitiveParameter]
        ?string $token,
    ): array {
        $config['allow_redirects'] ??= false;
        if ($token !== null) {
            if (($config['headers'] ?? null) !== null && !is_array($config['headers'])) {
                throw new \TypeError('Guzzle headers must be an array or null.');
            }

            // @mago-expect analysis:mixed-argument — Guzzle's headers accept integer keys as well.
            $headers = array_change_key_case($config['headers'] ?? [], CASE_LOWER);
            $headers[self::HEADER] = $token;
            $config['headers'] = $headers;
        }
        if (is_array($config['headers'] ?? null) && self::hasToken($config['headers'])) {
            $config = self::PRIVATE_OPTIONS + $config;
        }

        return $config;
    }

    private static function hasToken(array $headers): bool
    {
        return array_any(
            array_keys($headers),
            static fn(int|string $name): bool => strcasecmp((string) $name, self::HEADER) === 0,
        );
    }

    private static function guard(mixed $handler): mixed
    {
        if ($handler instanceof HandlerStack) {
            $stack = clone $handler;
            $stack->unshift(self::middleware(...), 'dapr_token_options');

            return $stack;
        }

        return is_callable($handler) ? self::middleware($handler) : $handler;
    }

    private static function middleware(callable $next): \Closure
    {
        // Enforce the policy after Guzzle has merged client defaults with the request's options.
        return static function (
            #[\SensitiveParameter]
            RequestInterface $request,
            #[\SensitiveParameter]
            array $options,
        ) use ($next): PromiseInterface {
            if ($request->hasHeader(self::HEADER)) {
                $options = self::PRIVATE_OPTIONS + $options;
            }
            return self::requirePromise($next($request, $options));
        };
    }

    private static function requirePromise(mixed $result): PromiseInterface
    {
        if (!$result instanceof PromiseInterface) {
            throw new \UnexpectedValueException('A Guzzle request handler must return a promise.');
        }

        return $result;
    }
}
