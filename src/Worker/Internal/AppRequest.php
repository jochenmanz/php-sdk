<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Dapr\Helpers\Internal\Environment;
use GuzzleHttp\Psr7\ServerRequest;

/**
 * Creates the requests that a worker passes to the app handler in place of the sidecar.
 *
 * @internal
 */
final class AppRequest
{
    private function __construct() {}

    /**
     * @param array<string, string> $headers
     */
    public static function create(string $method, string $path, array $headers = [], string $body = ''): ServerRequest
    {
        $token = Environment::get('APP_API_TOKEN');

        return new ServerRequest(
            $method,
            $path,
            [...$headers, ...($token === null ? [] : ['dapr-api-token' => $token])],
            $body,
        );
    }
}
