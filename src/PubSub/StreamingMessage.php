<?php

declare(strict_types=1);

namespace Dapr\PubSub;

/** Raw data bytes and CloudEvent attributes received from the sidecar, without lossy implicit decoding. */
final readonly class StreamingMessage
{
    /** @param array<array-key, mixed> $extensions */
    // @mago-expect lint:excessive-parameter-list — the CloudEvent envelope has these independent wire attributes.
    public function __construct(
        public string $id,
        public string $source,
        public string $type,
        public string $specVersion,
        public string $contentType,
        public string $data,
        public string $topic,
        public string $pubsubName,
        public string $path,
        public array $extensions = [],
    ) {}

    /** @throws \JsonException when the payload is not valid JSON. */
    public function json(): mixed
    {
        return json_decode($this->data, true, flags: JSON_THROW_ON_ERROR);
    }
}
