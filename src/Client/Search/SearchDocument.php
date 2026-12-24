<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/**
 * A document of a search index. Its content is the text of a JSON object; the SDK encodes it as base64.
 *
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class SearchDocument implements \JsonSerializable
{
    /** @param array<string, string> $metadata */
    public function __construct(
        public string $id,
        public string $content = '',
        public array $metadata = [],
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            AlphaResponse::string($value, 'id'),
            AlphaResponse::bytes(AlphaResponse::string($value, 'content')),
            AlphaResponse::strings($value, 'metadata'),
        );
    }

    /**
     * @return array{id: string, content: string, metadata: object}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'content' => base64_encode($this->content), 'metadata' => (object) $this->metadata];
    }
}
