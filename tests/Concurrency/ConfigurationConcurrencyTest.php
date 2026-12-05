<?php

declare(strict_types=1);

use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\ConfigurationStreamUnsupported;
use Dapr\Mocks\VirtualSidecar;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ConfigurationConcurrencyTest extends TestCase
{
    public function testAFiniteRegistrationIsUnsubscribedByAPromiseChainNotANestedWait(): void
    {
        // subscribe answers with a finite JSON registration, as Dapr 1.19 does; each call takes two ticks
        $sidecar = new VirtualSidecar(defaultLatency: 2, answers: static fn(string $path): ?array => (
            str_ends_with($path, '/subscribe') ? [200, '{"id":"sub-1"}', ['Content-Type' => 'application/json']] : null
        ));
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);
        $outcomes = [];
        $subscribe = static function () use ($handler, &$outcomes): void {
            try {
                $handler->subscribe('config', static fn() => null);
            } catch (ConfigurationStreamUnsupported $unsupported) {
                $outcomes[] = $unsupported;
            }
        };

        Concurrent::all($subscribe, $subscribe);

        self::assertCount(2, $outcomes);
        foreach ($outcomes as $unsupported) {
            self::assertSame('sub-1', $unsupported->subscriptionId);
            self::assertTrue($unsupported->cleanedUp, 'the registration was unsubscribed');
        }
        self::assertSame(
            4,
            $sidecar->now,
            'subscribe and unsubscribe of both tasks ran side by side: 2 + 2 ticks, not 8',
        );
        self::assertCount(4, $sidecar->requested);
    }

    public function testASubscriptionStreamStillWorksInsideAGroupButBlocksIt(): void
    {
        $sse = "data: {\"id\":\"1\",\"items\":{}}\n\ndata: {\"id\":\"2\",\"items\":{}}\n\n";
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/event-stream'], $sse),
            new Response(200, [], '{"ok":true}'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock), GuzzleTransport::POLLED_OPTION => true]);
        $handler = new ConfigurationHandler(new GuzzleTransport($client));
        $events = [];

        Concurrent::all(static function () use ($handler, &$events): void {
            $handler->subscribe('config', static function ($event, $stream) use (&$events): void {
                $events[] = $event->id;
                if (count($events) === 2) {
                    $stream->stop();
                }
            });
        });

        self::assertSame(['1', '2'], $events);
    }
}
