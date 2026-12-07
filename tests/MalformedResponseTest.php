<?php

declare(strict_types=1);

use Dapr\Actors\ActorReference;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\SearchHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DaprThrowable;
use Dapr\Exceptions\MalformedResponse;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

require_once __DIR__ . '/DaprTests.php';

/**
 * A sidecar that answers 200 with a body of the wrong shape must surface as an SDK exception, so one
 * `catch (DaprThrowable)` covers it; a bare \TypeError would escape.
 */
class MalformedResponseTest extends DaprTests
{
    /**
     * @return iterable<string, array{Closure(\GuzzleHttp\Client): mixed, string}>
     */
    public static function malformedCalls(): iterable
    {
        yield 'configuration' => [
            static fn(\GuzzleHttp\Client $client): mixed => new \Dapr\Client\Handlers\ConfigurationHandler(
                new GuzzleTransport($client),
            )->get('store', ['key']),
            '5',
        ];
        yield 'actor reminder' => [
            static fn(\GuzzleHttp\Client $client): mixed => new \Dapr\Client\Handlers\ActorHandler(
                new GuzzleTransport($client),
                new \Dapr\Client\ReentrancyTokenContext(),
            )->getActorReminder(new ActorReference('1', 'Type'), 'reminder'),
            '5',
        ];
        yield 'secret' => [
            static fn(\GuzzleHttp\Client $client): mixed => new \Dapr\Client\Handlers\SecretsHandler(
                new GuzzleTransport($client),
            )->get('store', 'key'),
            '5',
        ];
        yield 'bulk secrets' => [
            static fn(\GuzzleHttp\Client $client): mixed => new \Dapr\Client\Handlers\SecretsHandler(
                new GuzzleTransport($client),
            )->getBulk('store'),
            '"text"',
        ];
        yield 'lock' => [
            static fn(\GuzzleHttp\Client $client): mixed => new \Dapr\Client\Handlers\LockHandler(
                new GuzzleTransport($client),
            )->lock('store', 'resource', 'owner', 60),
            '{"success":"true"}',
        ];
        yield 'job' => [
            static fn(\GuzzleHttp\Client $client): mixed => new JobsHandler(new GuzzleTransport($client))->get('job'),
            '5',
        ];
        yield 'conversation' => [
            static fn(\GuzzleHttp\Client $client): mixed => new ConversationHandler(
                new GuzzleTransport($client),
            )->converse('llm', [['content' => 'hi']]),
            '5',
        ];
        yield 'alpha search response' => [
            static fn(\GuzzleHttp\Client $client): mixed => new SearchHandler(new GuzzleTransport($client))->getIndex(
                'store',
                'index',
            ),
            '5',
        ];
    }

    /**
     * @param Closure(\GuzzleHttp\Client): mixed $call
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
     * @param Closure(\GuzzleHttp\Client): mixed $call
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
