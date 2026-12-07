<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Psr\Http\Message\ResponseInterface;

/**
 * The sidecar answered successfully, but the body has not the shape the call needs, such as a JSON string where an
 * object is documented. Usually a version mismatch between the SDK and the sidecar or a component that replies
 * unexpectedly. {@see getStatusCode()} and {@see getResponseBody()} show what arrived.
 */
class MalformedResponse extends DaprException
{
    /**
     * @param string      $expected What the call needed, such as "a JSON object".
     * @param string|null $body     The bytes already read from the response stream; omit only when the stream has not
     *                              been consumed yet (a non-seekable stream cannot be read twice).
     */
    public static function expected(string $expected, ResponseInterface $response, ?string $body = null): self
    {
        $body ??= (string) $response->getBody();
        $status = $response->getStatusCode();

        return new self("The sidecar's answer is not {$expected}.", $status, null, null, $status, $body);
    }
}
