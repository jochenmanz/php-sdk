<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Helpers\JsonHelper;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 */
final class ConfigurationRegistration
{
    private function __construct() {}

    /**
     * @return ?non-empty-string the `id` from the sidecar's `{"id": "..."}` registration response
     */
    public static function id(mixed $registration): ?string
    {
        if (!is_array($registration) || !is_string($registration['id'] ?? null) || $registration['id'] === '') {
            return null;
        }

        return $registration['id'];
    }

    /**
     * @return array{body: string, id: ?non-empty-string} the ID is null when the body carries none
     */
    public static function readAndClose(ResponseInterface $response): array
    {
        $stream = $response->getBody();
        try {
            $body = $stream->getContents();
        } finally {
            $stream->close();
        }

        try {
            // @mago-expect analysis:mixed-assignment — decoded JSON; the ID is checked by id()
            $registration = JsonHelper::decode($body);
        } catch (\JsonException) {
            $registration = null;
        }

        return ['body' => $body, 'id' => self::id($registration)];
    }
}
