<?php

declare(strict_types=1);

use Dapr\PubSub\CloudEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Decoding of the CloudEvents the Dapr 1.19 sidecar delivers to a subscriber.
 */
class CloudEventDecodingTest extends TestCase
{
    public function testDecodesAFullDaprDeliveryIncludingExtensionFields(): void
    {
        $event = CloudEvent::fromArray([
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
            'expiration' => '2026-11-11T10:00:00Z',
        ]);

        self::assertSame('b7b5c0de', $event->id);
        self::assertSame('orders-app', $event->source);
        self::assertSame('com.dapr.event.sent', $event->type);
        self::assertSame('application/json', $event->data_content_type);
        self::assertSame(['orderId' => 42], $event->data);
        self::assertSame('orders', $event->topic);
        self::assertSame('orderpubsub', $event->pubsub_name);
        self::assertTrue($event->validate());
    }

    public function testDecodesTheRawPayloadWrapping(): void
    {
        $event = CloudEvent::fromArray([
            'specversion' => '1.0',
            'id' => 'raw-1',
            'source' => 'orders-app',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => 'text/plain',
            'data_base64' => base64_encode('plain text'),
        ]);

        self::assertSame('plain text', $event->data);
        self::assertSame('text/plain', $event->data_content_type);
    }

    public function testKeepsNonJsonDataAsItIs(): void
    {
        $event = CloudEvent::fromArray([
            'specversion' => '1.0',
            'id' => 'xml-1',
            'source' => 's',
            'type' => 't',
            'datacontenttype' => 'text/xml',
            'data' => '<note>hi</note>',
        ]);

        self::assertSame('<note>hi</note>', $event->data);
    }

    public function testAnEventWithoutDataHasNullData(): void
    {
        $event = CloudEvent::fromArray(['specversion' => '1.0', 'id' => 'a', 'source' => 's', 'type' => 't']);

        self::assertNull($event->data);
        self::assertNull($event->time);
    }

    #[DataProvider('validTimes')]
    public function testParsesRfc3339TimesAsTheSameInstant(string $time, string $utc): void
    {
        $event = CloudEvent::fromArray(['specversion' => '1.0', 'id' => 'a', 'source' => 's', 'type' => 't', 'time' => $time]);

        self::assertNotNull($event->time, $time);
        self::assertSame($utc, $event->time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validTimes(): iterable
    {
        yield 'Z' => ['2020-09-23T06:23:21Z', '2020-09-23T06:23:21.000000'];
        yield 'fraction and Z' => ['2026-11-10T09:15:30.123Z', '2026-11-10T09:15:30.123000'];
        yield 'microseconds' => ['2026-11-10T09:15:30.123456Z', '2026-11-10T09:15:30.123456'];
        yield 'nanoseconds as Go writes them' => ['2026-11-10T09:15:30.123456789Z', '2026-11-10T09:15:30.123456'];
        yield 'positive offset' => ['2026-11-10T11:15:30+02:00', '2026-11-10T09:15:30.000000'];
        yield 'fraction and negative offset' => ['2026-11-10T04:15:30.5-05:00', '2026-11-10T09:15:30.500000'];
    }

    #[DataProvider('invalidTimes')]
    public function testAnUnparseableTimeIsNullAndDoesNotFailDecoding(mixed $time): void
    {
        $event = CloudEvent::fromArray(['specversion' => '1.0', 'id' => 'a', 'source' => 's', 'type' => 't', 'time' => $time]);

        self::assertNull($event->time);
        self::assertSame('a', $event->id);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidTimes(): iterable
    {
        yield 'garbage' => ['yesterday-ish'];
        yield 'relative keyword' => ['now'];
        yield 'date only' => ['2026-11-10'];
        yield 'impossible date' => ['2026-13-45T25:61:61Z'];
        yield 'empty' => [''];
        yield 'number' => [1_700_000_000];
        yield 'array' => [['2026-11-10T09:15:30Z']];
    }

    /**
     * @param array<string, mixed> $raw
     */
    #[DataProvider('undecodableEvents')]
    public function testRejectsEventsThatAreNotCloudEvents(array $raw, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        CloudEvent::fromArray($raw);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function undecodableEvents(): iterable
    {
        $valid = ['specversion' => '1.0', 'id' => 'a', 'source' => 's', 'type' => 't'];

        yield 'no specversion' => [['id' => 'a', 'source' => 's', 'type' => 't'], 'spec version 1.0'];
        yield 'other specversion' => [[...$valid, 'specversion' => '0.3'], 'spec version 1.0'];
        yield 'no id' => [array_diff_key($valid, ['id' => 1]), "'id'"];
        yield 'no source' => [array_diff_key($valid, ['source' => 1]), "'source'"];
        yield 'no type' => [array_diff_key($valid, ['type' => 1]), "'type'"];
        yield 'array id' => [[...$valid, 'id' => ['x']], "'id'"];
        yield 'invalid base64' => [[...$valid, 'data_base64' => '***not base64***'], 'data_base64'];
        yield 'non-string base64' => [[...$valid, 'data_base64' => 12], 'data_base64'];
    }

    public function testParseStillAcceptsAJsonDocument(): void
    {
        $event = CloudEvent::parse('{"specversion":"1.0","id":"a","source":"s","type":"t","time":"2020-09-23T06:23:21Z"}');

        self::assertSame('a', $event->id);
        self::assertNotNull($event->time);
    }
}
