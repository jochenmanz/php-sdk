<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\SearchHandler;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DaprThrowable;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

class MalformedResponseTest extends DaprTests
{
    /**
     * @return iterable<string, array{Closure(SidecarTransport): mixed, string}>
     */
    public static function malformedCalls(): iterable
    {
        yield 'configuration' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\ConfigurationHandler(
                $client,
            )->get('store', ['key']),
            '5',
        ];
        yield 'actor reminder' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\ActorHandler(
                $client,
                new \Dapr\Client\Internal\ReentrancyTokenContext(),
            )->getReminder(new ActorReference('1', 'Type'), 'reminder'),
            '5',
        ];
        yield 'secret' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\SecretsHandler(
                $client,
            )->get('store', 'key'),
            '5',
        ];
        yield 'bulk secrets' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\SecretsHandler(
                $client,
            )->getBulk('store'),
            '"text"',
        ];
        yield 'lock' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\LockHandler(
                $client,
            )->lock('store', 'resource', 'owner', 60),
            '{"success":"true"}',
        ];
        yield 'job' => [
            static fn(SidecarTransport $client): mixed => new JobsHandler($client)->get('job'),
            '5',
        ];
        yield 'conversation' => [
            static fn(SidecarTransport $client): mixed => new ConversationHandler(
                $client,
            )->converse('llm', [['content' => 'hi']]),
            '5',
        ];
        yield 'bulk state non-object item or missing key' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\StateHandler(
                $client,
            )->getBulk('store', ['a']),
            '[{"data":1}]',
        ];
        yield 'state get, not JSON' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\StateHandler(
                $client,
            )->get('store', 'a'),
            'not json',
        ];
        yield 'bulk state non-string ETag' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\StateHandler(
                $client,
            )->getBulk('store', ['a']),
            '[{"key":"a","data":1,"etag":{"v":1}}]',
        ];
        yield 'state query, results not a list' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\StateHandler(
                $client,
            )->query('store', []),
            '{"results":"none"}',
        ];
        yield 'metadata actor missing type' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\MetadataHandler(
                $client,
            )->get(),
            '{"id":"app","actors":[{"count":1}]}',
        ];
        yield 'metadata, not JSON' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\MetadataHandler(
                $client,
            )->get(),
            'not json',
        ];
        yield 'workflow start missing instance ID' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\WorkflowHandler(
                $client,
            )->schedule('wf'),
            '{}',
        ];
        yield 'workflow state missing runtimeStatus' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\WorkflowHandler(
                $client,
            )->getState('id'),
            '{"instanceID":"id"}',
        ];
        yield 'secret, not JSON' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\SecretsHandler(
                $client,
            )->get('store', 'key'),
            'not json at all',
        ];
        yield 'job, not JSON' => [
            static fn(SidecarTransport $client): mixed => new JobsHandler($client)->get('job'),
            'not json at all',
        ];
        yield 'conversation, not JSON' => [
            static fn(SidecarTransport $client): mixed => new ConversationHandler(
                $client,
            )->converse('llm', [['content' => 'hi']]),
            'not json at all',
        ];
        yield 'actor state, not JSON' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\ActorHandler(
                $client,
                new \Dapr\Client\Internal\ReentrancyTokenContext(),
            )->getState(new ActorReference('1', 'Type'), 'key'),
            'not json at all',
        ];
        yield 'actor method, not JSON' => [
            static fn(SidecarTransport $client): mixed => new \Dapr\Client\Handlers\ActorHandler(
                $client,
                new \Dapr\Client\Internal\ReentrancyTokenContext(),
            )->invoke('GET', new ActorReference('1', 'Type'), 'm'),
            'not json at all',
        ];
        yield 'alpha search response' => [
            static fn(SidecarTransport $client): mixed => new SearchHandler($client)->getIndex(
                'store',
                'index',
            ),
            '5',
        ];
    }

    /**
     * @param Closure(SidecarTransport): mixed $call
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedCalls')]
    public function testAResponseOfTheWrongShapeIsADaprThrowable(Closure $call, string $body): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: $body)]);

        try {
            $call($stack->client);
            self::fail('A malformed response must not be accepted.');
        } catch (DaprThrowable $failure) {
            self::assertInstanceOf(MalformedResponse::class, $failure);
            self::assertInstanceOf(DaprException::class, $failure);
            self::assertSame(200, $failure->getStatusCode());
            self::assertSame($body, $failure->getResponseBody());
        }
    }

    /**
     * @param Closure(SidecarTransport): mixed $call
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedCalls')]
    public function testNonSeekableResponseStreamRetainsItsBodyOnMalformedResponse(Closure $call, string $body): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: new NoSeekStream(Utils::streamFor($body)))]);

        try {
            $call($stack->client);
            self::fail('A malformed response must not be accepted.');
        } catch (MalformedResponse $failure) {
            self::assertSame(200, $failure->getStatusCode());
            self::assertSame($body, $failure->getResponseBody());
        }
    }
}
