<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Handlers\ConversationHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class ConversationHandlerTest extends TestCase
{
    private array $history = [];

    private function createHandler(array $responses): ConversationHandler
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(\GuzzleHttp\Middleware::history($this->history));
        $client = new Client(['handler' => $stack]);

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
            parameters: ['maxTokens' => 40],
            metadata: ['tenant' => 'acme', 'retries' => 2],
            tools: [['type' => 'function']],
            toolChoice: 'auto',
        );

        $this->assertSame('Reply', $result->text());
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1.0-alpha2/conversation/echo/converse', $request->getUri()->getPath());
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        ksort($body);
        self::assertSame([
            'contextId' => 'chat-123',
            'inputs' => [['messages' => [['ofUser' => ['content' => [['text' => 'Hello']]]]]]],
            'metadata' => ['tenant' => 'acme', 'retries' => '2'],
            'parameters' => ['maxTokens' => 40],
            'scrubPii' => false,
            'temperature' => 0.7,
            'toolChoice' => 'auto',
            'tools' => [['type' => 'function']],
        ], $body);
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
