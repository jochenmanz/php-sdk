<?php

declare(strict_types=1);

namespace Dapr\Client;

use GuzzleHttp\Client;

class DaprHttpClient
{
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
