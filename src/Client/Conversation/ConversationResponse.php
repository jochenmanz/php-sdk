<?php

declare(strict_types=1);

namespace Dapr\Client\Conversation;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class ConversationResponse
{
    /**
     * @internal
     *
     * @param list<ConversationChoice> $choices
     * @param array<array-key, mixed> $raw
     */
    public function __construct(
        public array $choices,
        public ?string $contextId = null,
        public array $raw = [],
    ) {}

    /**
     * @param array<array-key, mixed> $response
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $response): self
    {
        $outputs = is_array($response['outputs'] ?? null) ? $response['outputs'] : [];
        $choices = [];
        foreach (array_filter($outputs, is_array(...)) as $output) {
            $list = is_array($output['choices'] ?? null) ? $output['choices'] : [];
            foreach (array_filter($list, is_array(...)) as $choice) {
                $choices[] = ConversationChoice::fromArray($choice);
            }
        }

        return new self(
            choices: $choices,
            contextId: is_string($response['contextId'] ?? null) ? $response['contextId'] : null,
            raw: $response,
        );
    }

    public function text(): ?string
    {
        return ($this->choices[0] ?? null)?->content;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function toolCalls(): array
    {
        return array_merge(
            [],
            ...array_map(static fn(ConversationChoice $choice): array => $choice->toolCalls, $this->choices),
        );
    }
}
