<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Client;

/** @internal */
final class TokenRequestOptions
{
    public static function client(#[\SensitiveParameter] array $config, #[\SensitiveParameter] ?string $token): Client
    {
        $config = self::configure($config, $token);
        $customHandler = ($config['handler'] ?? null) !== null;
        if ($customHandler) {
            $config['handler'] = TokenGuard::guard($config['handler'], $token);
        }
        // @mago-expect analysis:less-specific-nested-argument-type — Guzzle config is intentionally passed through from the public array parameter.
        $client = new Client($config);
        // Let Guzzle apply connection limits and transport sharing when it creates the default stack.
        if (!$customHandler) {
            TokenGuard::guardDefaultStack($client->getConfig('handler'), $token);
        }

        return $client;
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

            // @mago-expect analysis:less-specific-argument — Guzzle's headers accept integer keys as well.
            $headers = array_change_key_case($config['headers'] ?? [], CASE_LOWER);
            $headers[TokenGuard::HEADER] = $token;
            $config['headers'] = $headers;
        }
        if (is_array($config['headers'] ?? null) && self::hasToken($config['headers'])) {
            $config = TokenGuard::PRIVATE_OPTIONS + $config;
        }

        return $config;
    }

    private static function hasToken(array $headers): bool
    {
        return array_any(
            array_keys($headers),
            static fn(int|string $name): bool => strcasecmp((string) $name, TokenGuard::HEADER) === 0,
        );
    }
}
