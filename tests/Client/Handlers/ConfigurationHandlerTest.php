<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\ConfigurationItem;
use Dapr\Client\ConfigurationSubscription;
use Dapr\Client\DaprClient;
use Dapr\Exceptions\DaprException;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ConfigurationHandlerTest extends TestCase
{
    public function testItemsAreReadByKey(): void
    {
        $answer = '{"unreadable":null,"a":{"value":"1","version":"7"},"b":{"value":"2","version":"8"}}';
        $configuration = DaprClient::over(new MockTransport([new Response(200, [], $answer), new Response(204)]))->configuration;

        $items = $configuration->get('config');
        self::assertContainsOnlyInstancesOf(ConfigurationItem::class, $items);
        self::assertSame(['a' => '1', 'b' => '2'], array_map(static fn(ConfigurationItem $item): string => $item->value, $items));
        self::assertSame('7', $items['a']->version);
        self::assertSame([], $configuration->get('config', ['missing']), 'Dapr 1.19 answers 204 when none of the keys exist');
    }

    #[TestWith(['', 'sub-1'])]
    #[TestWith(['config', ''])]
    public function testASubscriptionNeedsAStoreAndAnId(string $store, string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigurationSubscription($store, $id);
    }

    public function testASubscriptionHasTheIdThatEndsIt(): void
    {
        $subscription = DaprClient::over(new MockTransport([new Response(200, [], "{\"id\":\"sub-1\"}\n")]))->configuration->subscribe('config');

        self::assertEquals(new ConfigurationSubscription('config', 'sub-1'), $subscription);
    }

    public function testASubscriptionWithoutAnIdIsAnError(): void
    {
        foreach (['{}', '{"id":""}', '{"id":7}', '["sub-1"]'] as $answer) {
            try {
                DaprClient::over(new MockTransport([new Response(200, [], $answer)]))->configuration->subscribe('config');
                self::fail("Nobody could end the subscription: {$answer}");
            } catch (DaprException $failure) {
                self::assertSame([200, $answer], [$failure->getStatusCode(), $failure->getResponseBody()]);
                self::assertStringContainsString('subscription ID', $failure->getMessage());
            }
        }
    }

    public function testOnlyTheSidecarConfirmsAnUnsubscribe(): void
    {
        foreach (['{"ok":true}' => true, '{}' => false, '{"ok":false}' => false, '{"ok":"true"}' => false, 'no JSON' => false, '' => false] as $answer => $isConfirmed) {
            $configuration = DaprClient::over(new MockTransport([new Response(200, [], $answer)]))->configuration;

            self::assertSame($isConfirmed, $configuration->unsubscribe('config', 'sub-1'), $answer);
        }
    }
}
