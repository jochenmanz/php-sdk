<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Tests\Fixtures\AppCallback\TopicLogger;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class TopicCallbackTestCase extends TestCase
{
    protected TopicLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->logger = new TopicLogger();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyRequiredAttributes(): iterable
    {
        yield 'id' => ['id'];
        yield 'source' => ['source'];
        yield 'type' => ['type'];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function cloudEventData(): array
    {
        return [
            'specversion' => '1.0',
            'id' => 'b7b5c0de',
            'source' => 'orders-app',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => 'application/json',
            'data' => ['orderId' => 42],
            'topic' => 'orders',
            'pubsubname' => 'orderpubsub',
            'traceid' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'tracestate' => '',
            'time' => '2026-11-10T09:15:30.123456789Z',
        ];
    }

    protected static function cloudEvent(): string
    {
        return json_encode(self::cloudEventData(), JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    protected static function bulkEnvelope(array $entries): string
    {
        return json_encode([
            'id' => 'bulk-1',
            'type' => 'com.dapr.event.sent',
            'topic' => 'orders',
            'pubsubname' => 'orderpubsub',
            'metadata' => [],
            'entries' => $entries,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param (callable(DaprAppBuilder): mixed)|null $configure
     */
    protected function handler(?callable $configure = null): DaprAppHandler
    {
        $builder = new DaprAppBuilder()->logger($this->logger);
        if ($configure !== null) {
            $configure($builder);
        }

        return $builder->build();
    }

    /**
     * @param array<string, string> $headers
     */
    protected function request(string $method, string $path, string $body = '', array $headers = []): ServerRequestInterface
    {
        return new ServerRequest($method, $path, $headers, $body);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
