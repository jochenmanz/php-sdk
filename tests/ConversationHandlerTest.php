<?php

declare(strict_types=1);

use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\PromiseHandler;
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
        $promiseHandler = new PromiseHandler();

        return new ConversationHandler($client, $promiseHandler);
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

        $this->assertSame('Hello!', $result['outputs'][0]['choices'][0]['message']['content']);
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

        $this->assertSame('Reply', $result['outputs'][0]['choices'][0]['message']['content']);
    }
}
