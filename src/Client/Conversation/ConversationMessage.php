<?php

declare(strict_types=1);

namespace Dapr\Client\Conversation;

use JsonSerializable;

/**
 * One message of a conversation request: `ConversationMessage::user('What is Dapr?')`.
 */
final readonly class ConversationMessage implements JsonSerializable
{
    /**
     * @param array<string, mixed> $message the Dapr message object, such as `['ofUser' => [...]]`
     */
    private function __construct(
        private array $message,
    ) {}

    public static function user(string $text, ?string $name = null): self
    {
        return self::of('ofUser', $text, $name);
    }

    public static function system(string $text, ?string $name = null): self
    {
        return self::of('ofSystem', $text, $name);
    }

    public static function assistant(string $text, ?string $name = null): self
    {
        return self::of('ofAssistant', $text, $name);
    }

    /**
     * The result of a tool the model asked to call, answering its `$toolCallId`.
     */
    public static function tool(string $toolCallId, string $name, string $text): self
    {
        return new self(['ofTool' => ['toolId' => $toolCallId, 'name' => $name, 'content' => [['text' => $text]]]]);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->message;
    }

    private static function of(string $role, string $text, ?string $name): self
    {
        $body = ['content' => [['text' => $text]]];
        if ($name !== null) {
            $body['name'] = $name;
        }

        return new self([$role => $body]);
    }
}
