<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\ConfigurationSubscription;
use Dapr\Exceptions\DaprException;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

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

    public function testARegistrationWithoutKeysCoversAllKeys(): void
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

    public function testKeysAndMetadataMayHaveAnyIndexAndScalarType(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{}')]);

        $this->getNewConfigurationHandler($stack->client)->get('config', [3 => 'a', 7 => 2], ['limit' => 5, 'fresh' => true]);

        $this->assertRequestQueryString('key=a&key=2&metadata.limit=5&metadata.fresh=1', $stack->history[0]['request']);
    }
}
