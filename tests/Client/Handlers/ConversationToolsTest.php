<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Conversation\ConversationMessage;
use Dapr\Testing\FakeSidecar;
use PHPUnit\Framework\TestCase;

class ConversationToolsTest extends TestCase
{
    public function testToolCallsGoBackToTheModelWithTheirResults(): void
    {
        $calls = [['id' => 't1', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Berlin"}']]];
        $sidecar = new FakeSidecar();
        $sidecar->respond('POST', '/v1.0-alpha2/conversation/openai/converse', [
            'outputs' => [['choices' => [['message' => ['content' => '', 'toolCalls' => $calls]]]]],
        ]);
        $conversation = $sidecar->client()->conversation;

        $reply = $conversation->converse('openai', [ConversationMessage::user('Umbrella?')]);
        $conversation->converse('openai', [
            ConversationMessage::assistant('', toolCalls: $reply->toolCalls()),
            ConversationMessage::assistant('Let me see.', toolCalls: $calls),
            ConversationMessage::tool('t1', 'weather', 'rain'),
        ], maxTokens: 50, responseFormat: ['type' => 'object']);

        $body = $sidecar->requests[1]->json();
        self::assertSame([
            ['ofAssistant' => ['content' => [], 'toolCalls' => $calls]],
            ['ofAssistant' => ['content' => [['text' => 'Let me see.']], 'toolCalls' => $calls]],
            ['ofTool' => ['toolId' => 't1', 'name' => 'weather', 'content' => [['text' => 'rain']]]],
        ], $body['inputs'][0]['messages']);
        self::assertSame([50, ['type' => 'object']], [$body['maxTokens'], $body['responseFormat']]);
    }
}
