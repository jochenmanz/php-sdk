<?php

declare(strict_types=1);

namespace Dapr\Client\Conversation;

use JsonSerializable;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class ConversationMessage implements JsonSerializable
{
    /**
     * @param array<string, mixed> $message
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

    /**
     * An earlier answer of the model.
     *
     * @param list<array<array-key, mixed>> $toolCalls the functions it asked for, from {@see ConversationResponse::toolCalls()};
     *        send a {@see tool()} message with the result of each one after it
     */
    public static function assistant(string $text, ?string $name = null, array $toolCalls = []): self
    {
        return self::of('ofAssistant', $text, $name, $toolCalls === [] ? [] : ['toolCalls' => $toolCalls]);
    }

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

    /**
     * @param array<string, mixed> $more further fields of the message
     */
    private static function of(string $role, string $text, ?string $name, array $more = []): self
    {
        $body = ['content' => $text === '' && $more !== [] ? [] : [['text' => $text]], ...$more];
        if ($name !== null) {
            $body['name'] = $name;
        }

        return new self([$role => $body]);
    }
}
