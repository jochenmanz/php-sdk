<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Client\SidecarConfig;
use Dapr\Helpers\Internal\Environment;

/**
 * Creates the HTTP transport a worker reaches the app's web server with.
 *
 * @internal
 */
final class AppTransport
{
    private function __construct() {}

    /**
     * @param string $url where the app is served, such as `http://127.0.0.1:8080`
     * @param float $timeout seconds one request may take
     */
    public static function to(string $url, float $timeout): CurlTransport
    {
        // The app expects its own token on every callback, in the same header.
        return new CurlTransport(new SidecarConfig($url, Environment::get('APP_API_TOKEN')), $timeout);
    }
}
