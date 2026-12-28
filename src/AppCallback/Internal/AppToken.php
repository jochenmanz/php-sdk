<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\Exceptions\Internal\Unauthorized;
use Dapr\Helpers\Internal\Environment;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Accepts only requests with the token in `APP_API_TOKEN`, which the sidecar sends as `dapr-api-token`. Without the
 * variable, every request is accepted.
 *
 * @internal
 */
final class AppToken
{
    private function __construct() {}

    /**
     * @throws Unauthorized
     */
    public static function check(ServerRequestInterface $request, LoggerInterface $logger): void
    {
        $token = Environment::get('APP_API_TOKEN');
        // Dapr sends no token with the health checks of the app.
        $isHealthCheck = $request->getMethod() === 'GET' && $request->getUri()->getPath() === '/healthz';
        if ($isHealthCheck) {
            return;
        }
        if ($token === null) {
            self::reportMissing($request, $logger);
            return;
        }
        if (!hash_equals($token, $request->getHeader('dapr-api-token')[0] ?? '')) {
            throw new Unauthorized();
        }
    }

    /**
     * A token that arrives suggests that the app was meant to have it too.
     */
    private static function reportMissing(ServerRequestInterface $request, LoggerInterface $logger): void
    {
        if ($request->hasHeader('dapr-api-token')) {
            $logger->error(
                'A callback has a token in dapr-api-token, but the app finds no APP_API_TOKEN to compare it with, so it '
                . 'accepts every call. See https://github.com/jochenmanz/php-sdk/blob/main/docs/integration.md#tokens',
            );
        }
    }
}
