<?php

declare(strict_types=1);

namespace Dapr\Client;

use GuzzleHttp\Client;

class DaprHttpClient
{
    /**
     * The client every SDK entry point uses to reach its own sidecar: the sidecar's HTTP port on localhost, no
     * redirects, JSON in and out.
     *
     * @param string|int|null $httpPort Dapr's default, 3500, when null or empty: an unset `DAPR_HTTP_PORT` arrives as
     *                                  either
     */
    public static function sidecar(string|int|null $httpPort = null): Client
    {
        return self::create([
            'base_uri' => 'http://localhost:' . ($httpPort === null || $httpPort === '' ? '3500' : $httpPort),
            'allow_redirects' => false,
            'headers' => [
                'User-Agent' => 'DaprPHPSDK/v1.2',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    public static function create(array $config): Client
    {
        $token = getenv('DAPR_API_TOKEN');
        if ($token !== false && $token !== '') {
            if (array_key_exists('headers', $config)
                && $config['headers'] !== null
                && !is_array($config['headers'])
            ) {
                throw new \TypeError('Guzzle headers must be an array or null.');
            }

            // @mago-expect analysis:mixed-argument — array_change_key_case preserves integer keys, which Guzzle's header config shape allows.
            $headers = array_change_key_case($config['headers'] ?? [], CASE_LOWER);
            $headers['dapr-api-token'] = $token;
            $config['headers'] = $headers;
        }

        // @mago-expect analysis:less-specific-nested-argument-type — Guzzle config is intentionally passed through from the public array parameter.
        return new Client($config);
    }
}
