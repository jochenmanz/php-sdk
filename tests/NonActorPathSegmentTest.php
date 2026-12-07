<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

/**
 * Names that become path segments outside the actor API must be rejected before any request, as ActorHandler does.
 */
class NonActorPathSegmentTest extends DaprTests
{
    /** @return iterable<string, array{string}> */
    public static function reservedSegments(): iterable
    {
        yield 'parent segment' => ['..'];
        yield 'current segment' => ['.'];
        yield 'empty segment' => [''];
    }

    /** @return iterable<string, array{string}> */
    public static function traversingMethodNames(): iterable
    {
        yield 'climbs out of the invoke path' => ['../../state/store/key'];
        yield 'dot segment after a slash' => ['x/../y'];
    }

    /** Runs $call and asserts it throws InvalidArgumentException without sending a request. */
    private function assertRejectedBeforeAnyRequest(callable $call, array &$history): void
    {
        try {
            $call();
            self::fail('The identifier was accepted instead of being rejected.');
        } catch (\InvalidArgumentException) {
        }

        self::assertCount(0, $history, 'A request was sent for a rejected identifier.');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testStateStoreNameIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->get($segment, 'key'), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testStateKeyIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->get('store', $segment), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testSearchStoreNameIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(200, [], '{"index":"index","documentCount":"0"}')]);
        $handler = new \Dapr\Client\Handlers\SearchHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->getIndex($segment, 'index'), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testSearchIndexNameIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = new \Dapr\Client\Handlers\SearchHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->deleteIndex('store', $segment), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testVectorStoreNameIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, [], '{"collection":"c","dimensions":3,"metric":"COSINE"}'),
        ]);
        $handler = new \Dapr\Client\Handlers\VectorHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->getCollection($segment, 'c'), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testVectorCollectionNameIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = new \Dapr\Client\Handlers\VectorHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $this->assertRejectedBeforeAnyRequest(
            static fn() => $handler->deleteCollection('store', $segment),
            $stack->history,
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testSecretStoreNameIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewSecretsHandler($stack->client);

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->get($segment, 'secret'), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testSecretKeyIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewSecretsHandler($stack->client);

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->get('store', $segment), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testPubSubNameIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewPubSubHandler($stack->client);

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->publish($segment, 'topic', [
            'a' => 1,
        ]), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedSegments')]
    public function testWorkflowInstanceIdIsRejectedBeforeAnyRequest(string $segment): void
    {
        $stack = $this->getHttpClientStack([new Response(
            200,
            [],
            '{"instanceID":"x","runtimeStatus":"RUNNING","createdAt":"2026-01-01T00:00:00Z","lastUpdatedAt":"2026-01-01T00:00:00Z"}',
        )]);
        $handler = $this->getNewWorkflowHandler($stack->client);

        $this->assertRejectedBeforeAnyRequest(static fn() => $handler->getWorkflowState($segment), $stack->history);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('traversingMethodNames')]
    public function testInvokeMethodNameCannotClimbOutOfItsPath(string $methodName): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = new \Dapr\Client\Handlers\InvokeHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $this->assertRejectedBeforeAnyRequest(
            static fn() => $handler->invoke('target-app', $methodName),
            $stack->history,
        );
    }
}
