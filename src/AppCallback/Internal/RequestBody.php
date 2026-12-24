<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\Exceptions\Internal\MalformedRequest;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @internal
 */
final class RequestBody
{
    /**
     * @return mixed the decoded JSON value; null for an empty body
     *
     * @throws MalformedRequest when the body is not valid JSON
     */
    public static function json(ServerRequestInterface $request): mixed
    {
        $body = (string) $request->getBody();
        if ($body === '') {
            return null;
        }

        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MalformedRequest('Request body is not valid JSON', previous: $exception);
        }
    }

    /**
     * @return mixed the decoded JSON value, or the raw body string if it is not valid JSON
     */
    public static function jsonOrRaw(string $body): mixed
    {
        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $body;
        }
    }

    /**
     * @return array<array-key, mixed> the decoded JSON object; empty for an empty body
     *
     * @throws MalformedRequest when the body is not a valid JSON object
     */
    public static function object(ServerRequestInterface $request): array
    {
        // @mago-expect analysis:mixed-assignment — decoded JSON has no static type; it is checked below
        $decoded = self::json($request);
        if ($decoded === null) {
            return [];
        }

        return is_array($decoded) ? $decoded : throw new MalformedRequest('Request body must be a JSON object');
    }
}
