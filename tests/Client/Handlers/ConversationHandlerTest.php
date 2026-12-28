<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Conversation\ConversationMessage;
use Dapr\Client\DaprClient;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ConversationHandlerTest extends TestCase
{
    public function testAConversationWithToolCalls(): void
    {
        $calls = [['id' => 't1', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Berlin"}']]];
        $transport = new MockTransport([
            self::answer(['finishReason' => 'tool_calls', 'message' => ['toolCalls' => $calls]]),
            self::answer(['finishReason' => 'stop', 'message' => ['content' => 'Take one.']]),
        ]);
        $conversation = DaprClient::over($transport)->conversation;

        $asked = [ConversationMessage::system('Be brief.'), ConversationMessage::user('Umbrella?')];
        $reply = $conversation->converse('openai', $asked);
        self::assertFalse(json_decode((string) $transport->lastRequest()?->getBody(), true)['scrubPii']);
        self::assertSame([null, 'c1', $calls], [$reply->text(), $reply->contextId, $reply->toolCalls()]);
        self::assertSame([
            ['ofSystem' => ['content' => [['text' => 'Be brief.']]]],
            ['ofUser' => ['content' => [['text' => 'Umbrella?']]]],
        ], self::sentMessages($transport));

        $reply = $conversation->converse('openai', [
            ConversationMessage::assistant('', toolCalls: $reply->toolCalls()),
            ConversationMessage::assistant('Let me see.', toolCalls: $calls),
            ConversationMessage::tool('t1', 'weather', 'rain'),
        ]);
        self::assertSame(['Take one.', 'stop'], [$reply->text(), $reply->choices[0]->finishReason]);
        self::assertSame([
            ['ofAssistant' => ['content' => [], 'toolCalls' => $calls]],
            ['ofAssistant' => ['content' => [['text' => 'Let me see.']], 'toolCalls' => $calls]],
            ['ofTool' => ['toolId' => 't1', 'name' => 'weather', 'content' => [['text' => 'rain']]]],
        ], self::sentMessages($transport));
    }

    public function testMixingMessagesWithRawInputsIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mixed with raw input arrays');
        DaprClient::over(new MockTransport())->conversation->converse('openai', [ConversationMessage::user('Hi'), ['messages' => []]]);
    }

    /** @param array<string, mixed> $choice */
    private static function answer(array $choice): Response
    {
        return new Response(200, [], json_encode(['contextId' => 'c1', 'outputs' => [['choices' => [$choice]]]]));
    }

    private static function sentMessages(MockTransport $transport): mixed
    {
        return json_decode((string) $transport->lastRequest()?->getBody(), true)['inputs'][0]['messages'];
    }
}
