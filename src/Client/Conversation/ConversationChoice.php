<?php

declare(strict_types=1);

namespace Dapr\Client\Conversation;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class ConversationChoice
{
    /**
     * @internal
     *
     * @param list<array<array-key, mixed>> $toolCalls the tool calls as the sidecar sent them (`id`, `function.name`,
     *                                                 `function.arguments`)
     */
    public function __construct(
        public ?string $content = null,
        public ?string $finishReason = null,
        public int $index = 0,
        public array $toolCalls = [],
    ) {}

    /**
     * @param array<array-key, mixed> $choice
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $choice): self
    {
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $toolCalls = is_array($message['toolCalls'] ?? null)
            ? array_values(array_filter($message['toolCalls'], is_array(...)))
            : [];

        return new self(
            content: is_string($message['content'] ?? null) ? $message['content'] : null,
            finishReason: is_string($choice['finishReason'] ?? null) ? $choice['finishReason'] : null,
            index: is_int($choice['index'] ?? null) ? $choice['index'] : 0,
            toolCalls: $toolCalls,
        );
    }
}
