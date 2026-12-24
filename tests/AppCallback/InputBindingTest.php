<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Tests\Fixtures\AppCallback\RecordingBindingHandler;
use PHPUnit\Framework\Attributes\DataProvider;

final class InputBindingTest extends CallbackTestCase
{
    /** @return iterable<string, array{string|null, string, string}> */
    public static function routes(): iterable
    {
        yield 'its name' => [null, '/cron', '/bindings/cron'];
        yield 'configured' => ['/bindings/cron', '/bindings/cron', '/cron'];
        yield 'configured without a slash' => ['bindings/cron', '/bindings/cron', '/cron'];
    }

    #[DataProvider('routes')]
    public function testABindingAnswersTheProbeAndReceivesEventsOnItsRouteOnly(?string $route, string $path, string $other): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', $binding, $route));

        self::assertSame(200, $handler->handle($this->request('OPTIONS', $path))->getStatusCode());
        self::assertSame([], $binding->events);
        self::assertSame(200, $handler->handle($this->request('POST', $path, '{}'))->getStatusCode());
        self::assertSame(['cron'], array_column($binding->events, 'name'));
        self::assertSame(404, $handler->handle($this->request('OPTIONS', $other))->getStatusCode());
    }

    public function testTheEventCarriesTheBodyAndTheHeadersButNotTheToken(): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('orders', $binding));

        $response = $handler->handle($this->request('POST', '/orders', '{"orderId":42}', [
            'Content-Type' => 'application/json',
            'dapr-api-token' => 's3cret',
            // Metadata of the component arrives as headers, for example the attributes of a message
            'X-Partition' => '3',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        $event = $binding->events[0];
        self::assertSame(['orderId' => 42], $event->data);
        self::assertSame('{"orderId":42}', $event->body);
        self::assertSame('application/json', $event->contentType);
        self::assertSame('3', $event->metadata['X-Partition']);
        self::assertArrayNotHasKey('dapr-api-token', $event->metadata);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function payloads(): iterable
    {
        yield 'number' => ['17', 17];
        yield 'none' => ['', ''];
        yield 'not JSON' => ['plain text, not {json}', 'plain text, not {json}'];
    }

    #[DataProvider('payloads')]
    public function testABodyThatIsNoObjectReachesTheHandler(string $body, mixed $data): void
    {
        $binding = new RecordingBindingHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', $binding));

        $response = $handler->handle($this->request('POST', '/cron', $body, ['Content-Type' => 'application/json']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([$data, $body], [$binding->events[0]->data, $binding->events[0]->body]);
    }

    public function testAnythingButNullIsAnsweredAsJson(): void
    {
        foreach ([[['to' => ['queue']], '{"to":["queue"]}'], [false, 'false']] as [$result, $body]) {
            $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->binding('cron', new RecordingBindingHandler($result)));

            $response = $handler->handle($this->request('POST', '/cron', '{}'));

            self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
            self::assertSame($body, (string) $response->getBody());
        }
    }
}
