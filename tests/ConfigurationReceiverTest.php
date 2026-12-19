<?php

declare(strict_types=1);

use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\ConfigurationItem;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;

class ConfigurationReceiverTest extends TestCase
{
    /** @var list<ConfigurationUpdate> */
    private array $updates = [];

    private function receiver(?RequestHandlerInterface $fallback = null, ?\Psr\Log\LoggerInterface $logger = null): ConfigurationReceiver
    {
        return new ConfigurationReceiver('configstore', function (ConfigurationUpdate $update): void {
            $this->updates[] = $update;
        }, $fallback, $logger);
    }

    private static function sidecarPost(string $target, string $body, string $method = 'POST'): ServerRequestInterface
    {
        return new ServerRequest($method, $target, ['Content-Type' => 'application/json'], $body);
    }

    /** @return array<string, mixed> */
    private static function error(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    public function testAnUpdateReachesTheHandlerTyped(): void
    {
        $response = $this->receiver()->handle(self::sidecarPost(
            '/configuration/configstore/flag',
            '{"id":"sub-1","items":{"flag":{"value":"on","version":"3","metadata":{"zone":"west"}}}}',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertEquals(
            [new ConfigurationUpdate('configstore', 'sub-1', ['flag' => new ConfigurationItem('on', '3', ['zone' => 'west'])], [])],
            $this->updates,
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function decoratedKeys(): iterable
    {
        // Dapr puts the raw key in the path: a slash adds segments, a "?" starts the query, "#" and after are lost
        yield 'a slash' => ['/configuration/configstore/team/flag', 'team/flag'];
        yield 'a query' => ['/configuration/configstore/flag?q', 'flag?q#h'];
        yield 'an encoded percent' => ['/configuration/configstore/a%25b', 'a%25b'];
        yield 'a path unlike the key' => ['/configuration/configstore/other', 'flag'];
    }

    #[DataProvider('decoratedKeys')]
    public function testTheKeyComesOnlyFromTheBody(string $target, string $key): void
    {
        $body = json_encode(['id' => 'sub-1', 'items' => [$key => ['value' => 'v', 'version' => '1']]]);

        $response = $this->receiver()->handle(self::sidecarPost($target, $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([$key], array_keys($this->updates[0]->items));
    }

    public function testAnEmptyObjectIsADeletionAndAnEmptyStringIsAValue(): void
    {
        $this->receiver()->handle(self::sidecarPost(
            '/configuration/configstore/gone',
            '{"id":"sub-1","items":{"gone":{},"blank":{"value":"","version":"2"},"7":{"value":"n","version":"1"}}}',
        ));

        $update = $this->updates[0];
        self::assertSame(['gone'], $update->deletedKeys);
        // PHP turns the numeric key "7" into an integer array key, as it does for configuration reads
        self::assertSame(['blank', 7], array_keys($update->items));
        self::assertSame('n', $update->items['7']->value);
        self::assertSame('', $update->items['blank']->value);
        self::assertSame('2', $update->items['blank']->version);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedPayloads(): iterable
    {
        yield 'empty body' => [''];
        yield 'not JSON' => ['{'];
        yield 'a JSON list' => ['[]'];
        yield 'no id' => ['{"items":{"a":{"value":"v"}}}'];
        yield 'an empty id' => ['{"id":"","items":{"a":{"value":"v"}}}'];
        yield 'no items' => ['{"id":"sub-1"}'];
        yield 'items as a list' => ['{"id":"sub-1","items":[{"value":"v"}]}'];
        yield 'an item that is a list' => ['{"id":"sub-1","items":{"a":[]}}'];
        yield 'an item that is a string' => ['{"id":"sub-1","items":{"a":"v"}}'];
        yield 'a numeric value' => ['{"id":"sub-1","items":{"a":{"value":1,"version":"1"}}}'];
        yield 'a numeric version' => ['{"id":"sub-1","items":{"a":{"value":"v","version":1}}}'];
        yield 'metadata as a list' => ['{"id":"sub-1","items":{"a":{"value":"v","metadata":["x"]}}}'];
        // Dapr omits an empty field; a present null is not an omitted field, so it is not read as the default
        yield 'a null value' => ['{"id":"sub-1","items":{"a":{"value":null,"version":"1"}}}'];
        yield 'a null version' => ['{"id":"sub-1","items":{"a":{"value":"v","version":null}}}'];
        yield 'null metadata' => ['{"id":"sub-1","items":{"a":{"value":"v","version":"1","metadata":null}}}'];
    }

    public function testOmittedFieldsTakeTheirEmptyDefaults(): void
    {
        $this->receiver()->handle(self::sidecarPost(
            '/configuration/configstore/a',
            '{"id":"sub-1","items":{"a":{"value":"x"},"b":{"version":"3"},"c":{"metadata":{"k":"v"}}}}',
        ));

        $items = $this->updates[0]->items;
        self::assertSame(['x', '', []], [$items['a']->value, $items['a']->version, $items['a']->metadata]);
        self::assertSame(['', '3', []], [$items['b']->value, $items['b']->version, $items['b']->metadata]);
        self::assertSame(['', '', ['k' => 'v']], [$items['c']->value, $items['c']->version, $items['c']->metadata]);
        self::assertSame([], $this->updates[0]->deletedKeys);
    }

    #[DataProvider('malformedPayloads')]
    public function testAMalformedPayloadIsRejectedWithoutCallingTheHandler(string $body): void
    {
        $response = $this->receiver()->handle(self::sidecarPost('/configuration/configstore/a', $body));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('ERR_MALFORMED_REQUEST', self::error($response)['errorCode']);
        self::assertSame([], $this->updates);
    }

    public function testAFailingHandlerAnswers500AndIsLogged(): void
    {
        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $context['exception'] ?? null];
            }
        };
        $failure = new \DomainException('boom');
        $receiver = new ConfigurationReceiver('configstore', static fn() => throw $failure, logger: $logger);

        $response = $receiver->handle(self::sidecarPost('/configuration/configstore/a', '{"id":"s","items":{"a":{}}}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'], self::error($response));
        self::assertSame([['error', $failure]], $logger->records);
    }

    /** @return iterable<string, array{string}> */
    public static function otherPaths(): iterable
    {
        yield 'another store' => ['/configuration/other/a'];
        yield 'a store whose name extends this one' => ['/configuration/configstore2/a'];
        yield 'the store without a key segment' => ['/configuration/configstore'];
        yield 'an app route' => ['/orders'];
    }

    #[DataProvider('otherPaths')]
    public function testOtherPathsAreNotFound(string $path): void
    {
        $response = $this->receiver()->handle(self::sidecarPost($path, '{"id":"s","items":{"a":{}}}'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('ERR_NOT_FOUND', self::error($response)['errorCode']);
        self::assertSame([], $this->updates);
    }

    #[DataProvider('otherPaths')]
    public function testOtherPathsGoToTheFallback(string $path): void
    {
        $fallback = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(299);
            }
        };

        $response = $this->receiver($fallback)->handle(self::sidecarPost($path, '{}'));

        self::assertSame(299, $response->getStatusCode());
    }

    public function testAnotherMethodIsNotAllowed(): void
    {
        $response = $this->receiver()->handle(self::sidecarPost('/configuration/configstore/a', '', 'GET'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
        self::assertSame([], $this->updates);
    }

    public function testMountedAsTheAppHandlersFallbackItIsBehindTheAppToken(): void
    {
        $previous = getenv('APP_API_TOKEN');
        putenv('APP_API_TOKEN=synthetic-token');
        try {
            $app = new DaprAppBuilder()->fallback($this->receiver())->build();
            $body = '{"id":"sub-1","items":{"a":{"value":"v","version":"1"}}}';

            $rejected = $app->handle(self::sidecarPost('/configuration/configstore/a', $body));
            $accepted = $app->handle(
                self::sidecarPost('/configuration/configstore/a', $body)->withHeader('dapr-api-token', 'synthetic-token'),
            );
        } finally {
            putenv($previous === false ? 'APP_API_TOKEN' : 'APP_API_TOKEN=' . $previous);
        }

        self::assertSame(401, $rejected->getStatusCode());
        self::assertSame(200, $accepted->getStatusCode());
        self::assertCount(1, $this->updates);
    }
}
