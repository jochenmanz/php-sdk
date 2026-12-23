<?php

use Dapr\Client\ConfigurationSubscription;
use Dapr\Exceptions\ConfigurationStreamUnsupported;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class ConfigurationHandlerTest extends DaprTests
{
    public function testGetConfiguration(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'key1' => ['value' => 'val1', 'version' => '1'],
                'key2' => ['value' => 'val2', 'version' => '2'],
            ])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $result = $handler->get('my-config', ['key1', 'key2']);

        $this->assertSame('val1', $result['key1']->value);
        $this->assertSame('1', $result['key1']->version);
        $this->assertSame('val2', $result['key2']->value);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/configuration/my-config', $request);
        $this->assertSame('key=key1&key=key2', $request->getUri()->getQuery());
    }

    public function testGetConfigurationWithMetadata(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['key1' => ['value' => 'val1', 'version' => '1']])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $handler->get('my-config', metadata: ['zone' => 'west']);

        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('metadata.zone=west', $request);
    }

    public function testGetConfigurationNoKeys(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $result = $handler->get('my-config');

        $this->assertSame([], $result);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/configuration/my-config', $request);
    }

    public function testAnEmptyReadIsAnEmptyMap(): void
    {
        // Dapr 1.19 returns 204 with no body when none of the requested keys exist.
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $this->assertSame([], $handler->get('my-config', ['missing']));
    }

    /** @return iterable<string, array{string, class-string<\Throwable>}> */
    public static function malformedReads(): iterable
    {
        yield 'empty body' => ['', \Dapr\Exceptions\MalformedResponse::class];
        yield 'not JSON' => ['{', \Dapr\Exceptions\MalformedResponse::class];
        yield 'JSON scalar' => ['"text"', \Dapr\Exceptions\MalformedResponse::class];
    }

    /** @param class-string<\Throwable> $failure */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedReads')]
    public function testAMalformedSuccessfulReadStillFails(string $body, string $failure): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: $body)]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $this->expectException($failure);
        $handler->get('my-config', ['key1']);
    }

    public function testAFailedReadStillRaisesTheSidecarError(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(500, body: json_encode(['errorCode' => 'ERR_CONFIGURATION_GET', 'message' => 'boom'])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->get('my-config', ['key1']);
            self::fail('Expected sidecar error to throw');
        } catch (\Dapr\Exceptions\DaprException $e) {
            self::assertSame(500, $e->getStatusCode());
            self::assertSame('ERR_CONFIGURATION_GET', $e->getDaprErrorCode());
        }
    }

    public function testRegistrationReturnsTheSidecarsSubscription(): void
    {
        // Dapr 1.19 returns a finite JSON registration containing only the subscription ID.
        $stack = $this->getHttpClientStack([
            new Response(200, ['Content-Type' => 'application/json'], "{\"id\":\"sub-1\"}\n"),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $subscription = $handler->register('team/config', ['flag a', 'b'], ['zone' => 'west']);

        self::assertEquals(new ConfigurationSubscription('team/config', 'sub-1'), $subscription);
        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/configuration/team%2Fconfig/subscribe', $request);
        $this->assertRequestQueryString('key=flag%20a&key=b&metadata.zone=west', $request);
    }

    public function testAsyncRegistrationResolvesToTheSubscription(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{"id":"sub-2"}')]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $subscription = $handler->register('config');

        self::assertSame('sub-2', $subscription->id);
        self::assertSame('config', $subscription->storeName);
        self::assertSame('', $stack->history[0]['request']->getUri()->getQuery(), 'Omitting keys subscribes to all keys');
    }

    /** @return iterable<string, array{string}> */
    public static function registrationsWithoutAnId(): iterable
    {
        yield 'missing id' => ['{}'];
        yield 'empty id' => ['{"id":""}'];
        yield 'numeric id' => ['{"id":7}'];
        yield 'JSON list' => ['["sub-1"]'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('registrationsWithoutAnId')]
    public function testARegistrationWithoutAnIdFails(string $body): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: $body)]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->register('config', ['a']);
            self::fail('Expected missing subscription ID to fail');
        } catch (DaprException $e) {
            self::assertSame(200, $e->getStatusCode());
            self::assertSame($body, $e->getResponseBody());
            self::assertStringContainsString('subscription ID', $e->getMessage());
        }
    }

    public function testAnUndecodableRegistrationFailsLikeAnyJsonResponse(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{')]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        $handler->register('config');
    }

    public function testARejectedRegistrationRaisesTheSidecarError(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(500, body: json_encode(['errorCode' => 'ERR_APP_CHANNEL_NIL', 'message' => 'no app'])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->register('config', ['a']);
            self::fail('Expected sidecar error to throw');
        } catch (DaprException $e) {
            self::assertSame('ERR_APP_CHANNEL_NIL', $e->getDaprErrorCode());
            self::assertCount(1, $stack->history);
        }
    }

    public function testASubscriptionNeedsAStoreAndAnId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigurationSubscription('config', '');
    }

    public function testUnsubscribeSendsTheSubscriptionId(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{"ok":true}')]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $subscription = new ConfigurationSubscription('team/config', 'sub 1');

        self::assertTrue($handler->unsubscribe($subscription->storeName, $subscription->id));
        $this->assertRequestMethod('GET', $stack->history[0]['request']);
        $this->assertRequestUri('/v1.0/configuration/team%2Fconfig/sub%201/unsubscribe', $stack->history[0]['request']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([200, '{}'])]
    #[\PHPUnit\Framework\Attributes\TestWith([200, '{"ok":false}'])]
    #[\PHPUnit\Framework\Attributes\TestWith([200, '{"ok":"true"}'])]
    #[\PHPUnit\Framework\Attributes\TestWith([200, 'invalid JSON'])]
    #[\PHPUnit\Framework\Attributes\TestWith([204, ''])]
    public function testUnsubscribeReturnsFalseWithoutConfirmation(int $status, string $body): void
    {
        $stack = $this->getHttpClientStack([new Response($status, body: $body)]);

        self::assertFalse($this->getNewConfigurationHandler($stack->client)->unsubscribe('config', 'sub-1'));
    }

    public function testUnsubscribeRejectsAStatusThatIsNotSuccessInsteadOfReturningFalse(): void
    {
        $stack = $this->getHttpClientStack([new Response(199, body: '{"ok":true}')]);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $this->getNewConfigurationHandler($stack->client)->unsubscribe('config', 'sub-1');
    }

    public function testUnsubscribeRejectsHttpErrorWithHttpErrorsDisabled(): void
    {
        $stack = $this->getHttpClientStack([new Response(500, body: '{"message":"store unavailable"}')]);
        $client = new \GuzzleHttp\Client(['handler' => $stack->handlerStack, 'http_errors' => false]);

        $this->expectException(DaprException::class);
        $this->expectExceptionCode(500);
        $this->getNewConfigurationHandler($client)->unsubscribe('config', 'sub-1');
    }

    public function testTheLegacySubscribeUnsubscribesAFiniteJsonRegistrationAndNamesTheMigration(): void
    {
        $body = \GuzzleHttp\Psr7\Utils::streamFor("{\"id\":\"sub-1\"}\n");
        $stack = $this->getHttpClientStack([
            new Response(200, ['Content-Type' => 'application/json'], $body),
            new Response(200, body: '{"ok":true}'),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $events = 0;

        try {
            $handler->subscribe('config', static function () use (&$events): void {
                $events++;
            }, ['a']);
            self::fail('Expected ConfigurationStreamUnsupported to throw');
        } catch (ConfigurationStreamUnsupported $e) {
            self::assertSame('config', $e->storeName);
            self::assertSame('sub-1', $e->subscriptionId);
            self::assertTrue($e->cleanedUp);
            self::assertNull($e->getPrevious());
            self::assertStringContainsString('register()', $e->getMessage());
            self::assertStringContainsString('ConfigurationReceiver', $e->getMessage());
        }

        self::assertSame(0, $events);
        self::assertFalse($body->isReadable(), 'Registration response stream should be closed');
        self::assertCount(2, $stack->history, 'Should unsubscribe once without retrying');
        $this->assertRequestUri('/v1.0/configuration/config/sub-1/unsubscribe', $stack->history[1]['request']);
    }

    public function testAFailedLegacyCleanupKeepsTheIdAndTheCleanupFailure(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], '{"id":"sub-1"}'),
            new Response(500, body: '{"message":"failed to unsubscribe"}'),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->subscribe('config', static fn() => null);
            self::fail('Expected ConfigurationStreamUnsupported to throw');
        } catch (ConfigurationStreamUnsupported $e) {
            self::assertSame('sub-1', $e->subscriptionId);
            self::assertFalse($e->cleanedUp);
            self::assertInstanceOf(DaprException::class, $e->getPrevious());
            self::assertSame(500, $e->getPrevious()->getStatusCode());
            self::assertStringContainsString("unsubscribe('config', 'sub-1')", $e->getMessage());
            self::assertStringContainsString('did not confirm', $e->getMessage());
            self::assertStringContainsString('failed to unsubscribe', $e->getMessage());
        }

        self::assertCount(2, $stack->history, 'Cleanup should be attempted once');
    }

    public function testAnUnconfirmedLegacyCleanupIsNotReportedAsCleanedUp(): void
    {
        // A response other than `{"ok":true}` does not confirm removal, so unsubscribe() returns false instead of throwing
        $stack = $this->getHttpClientStack([
            new Response(200, ['Content-Type' => 'application/json'], '{"id":"sub-1"}'),
            new Response(200, body: '{"ok":false}'),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->subscribe('config', static fn() => null);
            self::fail('Expected ConfigurationStreamUnsupported to throw');
        } catch (ConfigurationStreamUnsupported $e) {
            self::assertSame('sub-1', $e->subscriptionId);
            self::assertFalse($e->cleanedUp);
            self::assertNull($e->getPrevious());
            self::assertSame(200, $e->getStatusCode());
            self::assertSame('{"id":"sub-1"}', $e->getResponseBody());
            self::assertStringContainsString("unsubscribe('config', 'sub-1')", $e->getMessage());
            self::assertStringContainsString('did not confirm', $e->getMessage());
        }

        self::assertCount(2, $stack->history, 'Cleanup should be attempted once');
    }

    /**
     * @return iterable<string, array{list<Response>, bool, bool}> cleanup responses, then whether cleanup is confirmed
     *                                                             and whether its failure is the previous exception
     */
    public static function legacyCleanupOutcomes(): iterable
    {
        yield 'confirmed' => [[new Response(200, body: '{"ok":true}')], true, false];
        yield 'not confirmed (false)' => [[new Response(200, body: '{"ok":false}')], false, false];
        yield 'failed' => [[new Response(500, body: '{"message":"failed to unsubscribe"}')], false, true];
        yield 'missing subscription ID' => [[], false, false];
    }

    /**
     * @param list<Response> $cleanup
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('legacyCleanupOutcomes')]
    public function testALegacyFailureKeepsTheRegistrationsOwnStatus(
        array $cleanup,
        bool $cleanedUp,
        bool $hasPrevious,
    ): void {
        // A 2xx other than 200 is a success for the transport, so it reaches the legacy cleanup like a 200 does
        $body = $cleanup === [] ? '{"ok":1}' : '{"id":"sub-1"}';
        $stack = $this->getHttpClientStack([
            new Response(202, ['Content-Type' => 'application/json'], $body),
            ...$cleanup,
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->subscribe('config', static fn() => null);
            self::fail('Expected ConfigurationStreamUnsupported to throw');
        } catch (ConfigurationStreamUnsupported $e) {
            self::assertSame(202, $e->getStatusCode());
            self::assertSame(202, $e->getCode());
            self::assertSame($body, $e->getResponseBody());
            self::assertSame($cleanedUp, $e->cleanedUp);
            self::assertSame($hasPrevious, $e->getPrevious() !== null);
        }
    }

    public function testALegacyRegistrationWithoutAnIdCannotBeCleanedUp(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, ['Content-Type' => 'application/json'], '{"ok":1}')]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->subscribe('config', static fn() => null);
            self::fail('Expected ConfigurationStreamUnsupported to throw');
        } catch (ConfigurationStreamUnsupported $e) {
            self::assertNull($e->subscriptionId);
            self::assertFalse($e->cleanedUp);
            self::assertStringContainsString('register()', $e->getMessage());
        }

        self::assertCount(1, $stack->history, 'Should not unsubscribe without a subscription ID');
    }

    public function testAStreamWithoutAContentTypeIsStillReadAsServerSentEvents(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: "data: {\"id\":\"sub-1\",\"items\":{\"a\":{\"value\":\"1\",\"version\":\"1\"}}}\n\n"),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $events = [];

        $stream = $handler->subscribe('config', static function ($event) use (&$events): void {
            $events[] = $event;
        });

        self::assertCount(1, $events);
        self::assertSame('1', $events[0]->items['a']->value);
        self::assertSame('sub-1', $stream->getSubscriptionId());
        self::assertCount(1, $stack->history);
    }

    public function testSubscribeProcessesSseEvents(): void
    {
        $sseBody = "data: {\"id\":\"1\",\"items\":{\"key1\":{\"value\":\"val1\",\"version\":\"1\"}}}\n\ndata: {\"id\":\"2\",\"items\":{\"key2\":{\"value\":\"val2\",\"version\":\"2\",\"metadata\":{\"zone\":\"west\"}}}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $events = [];
        $handler->subscribe('my-config', function ($event, $stream) use (&$events): void {
            $events[] = $event;
        }, keys: ['key1', 'key2']);

        $this->assertCount(2, $events);
        $this->assertSame('1', $events[0]->id);
        $this->assertArrayHasKey('key1', $events[0]->items);
        $this->assertSame('val1', $events[0]->items['key1']->value);
        $this->assertSame('1', $events[0]->items['key1']->version);
        $this->assertSame('2', $events[1]->id);
        $this->assertArrayHasKey('key2', $events[1]->items);
        $this->assertSame('val2', $events[1]->items['key2']->value);
        $this->assertSame('2', $events[1]->items['key2']->version);
        $this->assertSame(['zone' => 'west'], $events[1]->items['key2']->metadata);
    }

    public function testSubscribeWithKeys(): void
    {
        $sseBody = "data: {\"id\":\"1\",\"items\":{\"key1\":{\"value\":\"val1\",\"version\":\"1\"}}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $events = [];
        $handler->subscribe('my-config', function ($event, $stream) use (&$events): void {
            $events[] = $event;
        }, keys: ['key1']);

        $this->assertCount(1, $events);
        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/configuration/my-config/subscribe', $request);
        $this->assertStringContainsString('key1', $request->getUri()->getQuery());
    }

    public function testSubscribeWithMetadata(): void
    {
        $sseBody = "data: {\"id\":\"1\",\"items\":{}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $events = [];
        $handler->subscribe('my-config', function ($event, $stream) use (&$events): void {
            $events[] = $event;
        }, keys: ['key1'], metadata: ['zone' => 'east']);

        $this->assertCount(1, $events);
        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('key=key1&metadata.zone=east', $request);
    }

    public function testSubscribeStopWorks(): void
    {
        $sseBody = "data: {\"id\":\"1\",\"items\":{\"key1\":{\"value\":\"val1\",\"version\":\"1\"}}}\n\ndata: {\"id\":\"2\",\"items\":{\"key2\":{\"value\":\"val2\",\"version\":\"2\"}}}\n\ndata: {\"id\":\"3\",\"items\":{\"key3\":{\"value\":\"val3\",\"version\":\"3\"}}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
            new Response(200),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $events = [];
        $handler->subscribe('my-config', function ($event, $stream) use (&$events): void {
            $events[] = $event;
            if (\count($events) >= 2) {
                $stream->stop();
            }
        });

        $this->assertCount(2, $events);
        $this->assertSame('2', $events[1]->id);
    }

    public function testStoppingUnsubscribesOnTheSidecar(): void
    {
        $sseBody = "data: {\"id\":\"sub-1\",\"items\":{}}\n\ndata: {\"id\":\"sub-1\",\"items\":{}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
            new Response(200),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $stream = $handler->subscribe('my-config', static function ($event, $stream): void {
            $stream->stop();
        });

        $this->assertSame('sub-1', $stream->getSubscriptionId());
        $this->assertCount(2, $stack->history);
        $this->assertRequestUri('/v1.0/configuration/my-config/sub-1/unsubscribe', $stack->history[1]['request']);
    }

    public function testAFailedUnsubscribeStillClosesTheStream(): void
    {
        $body = \GuzzleHttp\Psr7\Utils::streamFor("data: {\"id\":\"sub-1\",\"items\":{}}\n\n");
        $stack = $this->getHttpClientStack([
            new Response(200, body: $body, headers: ['Content-Type' => 'text/event-stream']),
            new Response(500),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->subscribe('my-config', static function ($event, $stream): void {
                $stream->stop();
            });
            self::fail('Expected unsubscribe failure to throw');
        } catch (\Dapr\Exceptions\DaprException) {
            self::assertFalse($body->isReadable(), 'Stream should be closed');
        }
    }
}
