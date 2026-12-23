<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Helpers\Internal\Environment;
use GuzzleHttp\Client;

/**
 * Creates the HTTP transport a worker reaches the app's web server with.
 *
 * @internal
 */
final class AppTransport
{
    private const float CONNECT_TIMEOUT = 5.0;

    /** The scheduler already waits on the sidecar gRPC socket, so this client polls non-blockingly. */
    private const float SELECT_TIMEOUT = 0.0;

    private function __construct() {}

    /**
     * @param string $url where the app is served, such as `http://127.0.0.1:8080`
     * @param float $timeout seconds one request may take
     */
    public static function to(string $url, float $timeout, string $contentType): GuzzleTransport
    {
        $polled = HandlerStacks::curlUsable();
        $token = Environment::get('APP_API_TOKEN');

        return new GuzzleTransport(new Client([
            'base_uri' => rtrim($url, '/'),
            'allow_redirects' => false,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => $timeout,
            'headers' => [
                'Content-Type' => $contentType,
                // The app expects this header on every callback.
                ...($token === null ? [] : ['dapr-api-token' => $token]),
            ],
            'handler' => $polled
                ? HandlerStacks::polled(null, 0, self::SELECT_TIMEOUT)
                : HandlerStacks::unpolled(null, 0),
            GuzzleTransport::POLLED_OPTION => $polled,
        ]));
    }
}
