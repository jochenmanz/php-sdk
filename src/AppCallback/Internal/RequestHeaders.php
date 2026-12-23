<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Psr\Http\Message\ServerRequestInterface;

/**
 * @internal
 */
final class RequestHeaders
{
    /**
     * @return array<string, string> the request headers with multiple values joined, without the sidecar's API token
     */
    public static function metadata(ServerRequestInterface $request): array
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            if (strcasecmp((string) $name, 'dapr-api-token') === 0) {
                continue;
            }

            $headers[(string) $name] = implode(', ', $values);
        }

        return $headers;
    }
}
