<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Psr\Http\Message\ResponseInterface;

/**
 * The sidecar returned a successful status, but the response body does not match the expected schema (for example,
 * a JSON string where an object is required). Typically indicates an SDK/sidecar version mismatch or unexpected
 * component output. Inspect {@see getStatusCode()} and {@see getResponseBody()} for the raw response.
 */
final class MalformedResponse extends DaprException
{
    /**
     * @param string      $expected Description of the expected payload (e.g., "a JSON object").
     * @param string|null $body     Already-read response body bytes; omit only if the stream has not yet been read
     *                              (non-seekable streams cannot be read twice).
     *
     * @internal
     */
    public static function expected(string $expected, ResponseInterface $response, ?string $body = null): self
    {
        $body ??= (string) $response->getBody();
        $status = $response->getStatusCode();

        return new self("The sidecar's answer is not {$expected}.", $status, null, null, $status, $body);
    }
}
