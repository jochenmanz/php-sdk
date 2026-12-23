<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\Conversation\ConversationMessage;
use Dapr\Client\DaprClient;
use PHPUnit\Framework\TestCase;

/**
 * Dapr's echo component repeats the messages, asks for the first tool it is offered, and honors the token limit.
 */
class ConversationIntegrationTest extends TestCase
{
    public function testTheModelAsksForAToolAndGetsItsResult(): void
    {
        $client = DaprClient::create(timeout: 20.0);
        $client->sidecar->awaitStarted(maxAttempts: 30);
        $schema = ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]];
        $question = ConversationMessage::user('weather?');

        $reply = $client->conversation->converse('conversation', [$question], tools: [
            ['function' => ['name' => 'weather', 'description' => 'Weather in a city', 'parameters' => $schema]],
        ]);
        [$call] = $reply->toolCalls();
        self::assertSame('weather', $call['function']['name']);

        $answer = $client->conversation->converse('conversation', [
            $question,
            ConversationMessage::assistant('', toolCalls: $reply->toolCalls()),
            ConversationMessage::tool($call['id'], 'weather', 'sunny and warm'),
        ], maxTokens: 3, responseFormat: $schema);

        self::assertSame($reply->toolCalls(), $answer->toolCalls(), 'the sidecar has read the calls');
        self::assertSame('length', $answer->choices[0]->finishReason);
        self::assertSame('3', $answer->raw['outputs'][0]['usage']['completionTokens']);
    }
}
