<?php

declare(strict_types=1);

namespace Dapr\Client\Conversation;

/**
 * What a conversation component answered. {@see text()} is the first choice's text; the choices of every output
 * and the raw response are kept for tool calls, usage and provider-specific fields.
 */
final readonly class ConversationResponse
{
    /**
     * @param list<ConversationChoice> $choices the choices of every output, in order
     * @param array<array-key, mixed> $raw the decoded response, including `usage` and `model`
     */
    public function __construct(
        public array $choices,
        public ?string $contextId = null,
        public array $raw = [],
    ) {}

    /**
     * @param array<array-key, mixed> $response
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

    /**
     * The first choice's text; null when the model answered with tool calls only.
     */
    public function text(): ?string
    {
        return ($this->choices[0] ?? null)?->content;
    }

    /**
     * Every tool call the model asked for, across the choices.
     *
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
