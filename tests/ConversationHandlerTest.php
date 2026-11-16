<?php

declare(strict_types=1);

use Dapr\Client\Handlers\ConversationHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class ConversationHandlerTest extends TestCase
{
    private function createHandler(array $responses): ConversationHandler
    {
        $mock = new MockHandler($responses);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        return new ConversationHandler(new \Dapr\Client\Transport\GuzzleTransport($client));
    }

    public function testConverse(): void
    {
        $responseBody = json_encode([
            'outputs' => [
                [
                    'choices' => [
                        ['finishReason' => 'stop', 'message' => ['content' => 'Hello!']],
                    ],
                    'model' => 'gpt-4o',
                ],
            ],
        ]);

        $handler = $this->createHandler([new Response(200, [], $responseBody)]);
        $result = $handler->converse(
            componentName: 'openai',
            inputs: [
                ['messages' => [['ofUser' => ['content' => [['text' => 'Hi']]]]]],
            ],
        );

        $this->assertSame('Hello!', $result->text());
        $this->assertSame('stop', $result->choices[0]->finishReason);
    }

    public function testConverseWithContext(): void
    {
        $responseBody = json_encode(['outputs' => [['choices' => [['message' => ['content' => 'Reply']]]]]]);

        $handler = $this->createHandler([new Response(200, [], $responseBody)]);
        $result = $handler->converse(
            componentName: 'echo',
            inputs: [['messages' => [['ofUser' => ['content' => [['text' => 'Hello']]]]]]],
            contextId: 'chat-123',
            temperature: 0.7,
        );

        $this->assertSame('Reply', $result->text());
    }

    public function testMessagesAreSentAsOneInputAndToolCallsComeBackTyped(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'contextId' => 'c1',
            'outputs' => [['choices' => [[
                'finishReason' => 'tool_calls',
                'message' => ['toolCalls' => [['id' => 't1', 'function' => ['name' => 'weather', 'arguments' => '{}']]]],
            ]]]],
        ]))]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $handler = new ConversationHandler(new \Dapr\Client\Transport\GuzzleTransport(new Client(['handler' => $stack])));

        $result = $handler->converse('openai', [
            \Dapr\Client\Conversation\ConversationMessage::system('Be brief.'),
            \Dapr\Client\Conversation\ConversationMessage::user('Weather?'),
        ]);

        $this->assertSame(
            ['inputs' => [['messages' => [
                ['ofSystem' => ['content' => [['text' => 'Be brief.']]]],
                ['ofUser' => ['content' => [['text' => 'Weather?']]]],
            ], 'scrubPii' => false]], 'scrubPii' => false],
            json_decode((string) $history[0]['request']->getBody(), true),
        );
        $this->assertNull($result->text());
        $this->assertSame('c1', $result->contextId);
        $this->assertSame('t1', $result->toolCalls()[0]['id']);
    }

    public function testMixingMessagesWithRawInputsIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('mixed with raw input arrays');
        $this->createHandler([])->converse('openai', [
            \Dapr\Client\Conversation\ConversationMessage::system('Be brief.'),
            ['messages' => [['ofUser' => ['content' => [['text' => 'Hi']]]]]],
        ]);
    }
}
