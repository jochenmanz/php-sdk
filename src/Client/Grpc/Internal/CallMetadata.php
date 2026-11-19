<?php

declare(strict_types=1);

namespace Dapr\Client\Grpc\Internal;

/** @internal The metadata every native gRPC call sends: the caller's, with the configured API token on top. */
final class CallMetadata
{
    /**
     * Keys are lowercased, as gRPC sends them, so caller metadata cannot replace the configured token by changing the
     * case of `dapr-api-token`.
     *
     * @param array<string, list<string>> $metadata
     * @return array<string, list<string>>
     */
    public static function authenticated(array $metadata, #[\SensitiveParameter] ?string $apiToken): array
    {
        $metadata = array_change_key_case($metadata, CASE_LOWER);
        if ($apiToken !== null) {
            $metadata['dapr-api-token'] = [$apiToken];
        }

        return $metadata;
    }
}
