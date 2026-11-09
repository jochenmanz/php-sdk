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
            $headers = array_change_key_case($config['headers'] ?? [], CASE_LOWER);
            $headers['dapr-api-token'] = $token;
            $config['headers'] = $headers;
        }

        return new Client($config);
    }
}
