<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Helpers\JsonHelper;
use Psr\Http\Message\ResponseInterface;

/**
 * Reads the `{"id": "..."}` answer of a configuration subscription request.
 *
 * @internal
 */
final class ConfigurationRegistration
{
    private function __construct() {}

    /**
     * @return ?non-empty-string the `id` of the sidecar's `{"id": "..."}` registration answer
     */
    public static function id(mixed $registration): ?string
    {
        if (!is_array($registration) || !is_string($registration['id'] ?? null) || $registration['id'] === '') {
            return null;
        }

        return $registration['id'];
    }

    /**
     * Reads the body of a response that may be a stream, closes it, and takes the registration ID out of it.
     *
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
