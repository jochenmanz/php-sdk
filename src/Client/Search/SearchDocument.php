<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/** Content is a raw UTF-8 JSON object string; HTTP base64 encoding is handled by the SDK. */
final readonly class SearchDocument implements \JsonSerializable
{
    /** @param array<string, string> $metadata */
    public function __construct(
        public string $id,
        public string $content = '',
        public array $metadata = [],
    ) {}

    /** @param array<array-key, mixed> $value */
    public static function fromArray(array $value): self
    {
        return new self(
            AlphaResponse::string($value, 'id'),
            AlphaResponse::bytes(AlphaResponse::string($value, 'content')),
            AlphaResponse::strings($value, 'metadata'),
        );
    }

    /** @return array{id: string, content: string, metadata: object} */
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'content' => base64_encode($this->content), 'metadata' => (object) $this->metadata];
    }
}
