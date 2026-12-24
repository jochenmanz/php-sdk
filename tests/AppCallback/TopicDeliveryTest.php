<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\CountingFactory;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;

final class TopicDeliveryTest extends CallbackTestCase
{
    public function testTheHandlerReceivesTheEventWithItsSubscriptionAndHeaders(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('orderpubsub', 'orders'), $topic));

        $handler->handle($this->request('POST', '/dapr/pubsub/orderpubsub/orders', self::cloudEvent(), [
            'Content-Type' => 'application/cloudevents+json',
            'X-Tenant' => 'acme',
            'dapr-api-token' => 's3cret',
        ]));

        self::assertCount(1, $topic->events);
        $event = $topic->events[0];
        self::assertSame(['orderpubsub', 'orders', null], [$event->pubsubName, $event->topic, $event->entryId]);
        self::assertSame(['b7b5c0de', 'orders-app'], [$event->event->id, $event->event->source]);
        self::assertSame(['orderId' => 42], $event->event->data);
        self::assertSame('2026-11-10T09:15:30', $event->event->time?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'));
        self::assertSame('acme', $event->metadata['X-Tenant']);
        self::assertArrayNotHasKey('dapr-api-token', $event->metadata);
    }

    /** @return iterable<string, array{DeliveryStatus|null, string}> */
    public static function results(): iterable
    {
        yield 'nothing' => [null, 'SUCCESS'];
        yield 'success' => [DeliveryStatus::Success, 'SUCCESS'];
        yield 'retry' => [DeliveryStatus::Retry, 'RETRY'];
        yield 'drop' => [DeliveryStatus::Drop, 'DROP'];
    }

    #[DataProvider('results')]
    public function testDaprIsToldWhatTheHandlerReturned(?DeliveryStatus $result, string $status): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('ps', 't', '/t'), static fn() => $result));

        $response = $handler->handle($this->request('POST', '/t', self::cloudEvent()));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['status' => $status], $this->json($response));
    }

    public function testAHandlerThatReturnsNoStatusHasFailed(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('ps', 't', '/t'), static fn() => 'RETRY'));

        self::assertSame(500, $handler->handle($this->request('POST', '/t', self::cloudEvent()))->getStatusCode());
    }

    public function testAHandlerServiceIsCreatedForTheFirstEventAndThenReused(): void
    {
        $topic = new RecordingTopicHandler();
        $services = new CountingFactory($topic);
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->objectFactory($services)
            ->topic(new Subscription('ps', 't', '/t'), 'app.orders'));
        $handler->handle($this->request('GET', '/dapr/subscribe'));
        self::assertSame([], $services->requested);

        $handler->handle($this->request('POST', '/t', self::cloudEvent()));
        $handler->handle($this->request('POST', '/t', self::cloudEvent()));

        self::assertSame(['app.orders'], $services->requested);
        self::assertCount(2, $topic->events);
    }

    /** @return iterable<string, array{string}> */
    public static function undecodableDeliveries(): iterable
    {
        yield 'not JSON' => ['{not json'];
        yield 'no object' => ['"hello"'];
        yield 'no CloudEvent' => ['{"orderId":42}'];
        yield 'an attribute is empty' => ['{"specversion":"1.0","id":"","source":"s","type":"t"}'];
        yield 'bad Base64' => ['{"specversion":"1.0","id":"a","source":"s","type":"t","data_base64":"***"}'];
        yield 'a bulk delivery' => [self::bulkEnvelope([['entryId' => 'e1', 'event' => self::cloudEventData()]])];
    }

    #[DataProvider('undecodableDeliveries')]
    public function testAnUndecodableEventIsDroppedAndLoggedBecauseARetryCannotHelp(string $body): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('ps', 't', '/t'), $topic));

        $response = $handler->handle($this->request('POST', '/t', $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'DROP'], $this->json($response));
        self::assertSame([], $topic->events);
        self::assertCount(1, $this->logger->errors());
    }

    public function testARawPayloadStaysAPayloadEvenIfItLooksLikeACloudEvent(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(
            new Subscription('ps', 'raw', '/raw', ['rawPayload' => 'true']),
            $topic,
        ));
        $payload = '{"specversion":"1.0","id":"inner","source":"s","type":"t"}';

        $handler->handle($this->request('POST', '/raw', json_encode([
            'specversion' => '1.0',
            'id' => 'raw-1',
            'source' => 'orders-app',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => 'application/json',
            'data_base64' => base64_encode($payload),
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(['raw-1', $payload], [$topic->events[0]->event->id, $topic->events[0]->event->data]);
    }
}
