<?php

declare(strict_types=1);

namespace Dapr\Tests\PubSub;

use Dapr\PubSub\CloudEvent;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CloudEventTest extends TestCase
{
    private const RFC3339 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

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
        self::assertSame('application/json', $event->dataContentType);
        self::assertSame(['orderId' => 42], $event->data);
        self::assertSame('orders', $event->topic);
        self::assertSame('orderpubsub', $event->pubsubName);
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
        self::assertSame('text/plain', $event->dataContentType);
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
        yield 'nanosecond precision' => ['2026-11-10T09:15:30.123456789Z', '2026-11-10T09:15:30.123456'];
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
        yield 'invalid text' => ['yesterday-ish'];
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

        yield 'missing specversion' => [['id' => 'a', 'source' => 's', 'type' => 't'], 'spec version 1.0'];
        yield 'other specversion' => [[...$valid, 'specversion' => '0.3'], 'spec version 1.0'];
        yield 'missing id' => [array_diff_key($valid, ['id' => 1]), "'id'"];
        yield 'missing source' => [array_diff_key($valid, ['source' => 1]), "'source'"];
        yield 'missing type' => [array_diff_key($valid, ['type' => 1]), "'type'"];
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

    #[DataProvider('times')]
    public function testSerializedTimeIsRfc3339(string $time, string $expected): void
    {
        $json = $this->event(new DateTimeImmutable($time))->jsonSerialize();

        self::assertSame($expected, $json['time']);
        self::assertMatchesRegularExpression(self::RFC3339, $json['time']);
    }

    #[DataProvider('instants')]
    public function testDecodeOfSerializeKeepsTheInstant(string $time): void
    {
        $original = new DateTimeImmutable($time);

        $decoded = CloudEvent::fromArray(json_decode(
            json_encode($this->event($original), JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR,
        ));

        self::assertNotNull($decoded->time, $time);
        self::assertSame($original->format('U.u'), $decoded->time->format('U.u'));
        self::assertSame($original->getOffset(), $decoded->time->getOffset());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function times(): iterable
    {
        yield 'UTC' => ['2020-09-23T06:23:21+00:00', '2020-09-23T06:23:21Z'];
        yield 'UTC named zone' => ['2020-09-23 06:23:21 UTC', '2020-09-23T06:23:21Z'];
        yield 'microseconds' => ['2026-11-10T09:15:30.123456Z', '2026-11-10T09:15:30.123456Z'];
        yield 'milliseconds' => ['2026-11-10T09:15:30.5Z', '2026-11-10T09:15:30.500000Z'];
        yield 'positive offset' => ['2026-11-10T11:15:30+02:00', '2026-11-10T11:15:30+02:00'];
        yield 'fraction and negative offset' => ['2026-11-10T04:15:30.25-05:00', '2026-11-10T04:15:30.250000-05:00'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function instants(): iterable
    {
        foreach (self::times() as $name => [$time]) {
            yield $name => [$time];
        }
    }

    public function testNoTimeIsOmittedAndDecodesToNull(): void
    {
        $json = $this->event(null)->jsonSerialize();

        self::assertArrayNotHasKey('time', $json);
        self::assertNull(CloudEvent::fromArray($json)->time);
    }

    public function testTheFullEventRoundTrips(): void
    {
        $event = new CloudEvent(
            id: 'evt-1',
            source: 'orders-app',
            type: 'com.dapr.event.sent',
            data: ['orderId' => 42],
            dataContentType: 'application/json',
            subject: 'order/42',
            time: new DateTimeImmutable('2020-09-23T06:23:21+00:00'),
            traceId: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        );

        $decoded = CloudEvent::fromArray($event->jsonSerialize());

        self::assertSame($event->id, $decoded->id);
        self::assertSame($event->source, $decoded->source);
        self::assertSame($event->type, $decoded->type);
        self::assertSame($event->dataContentType, $decoded->dataContentType);
        self::assertSame($event->subject, $decoded->subject);
        self::assertSame($event->traceId, $decoded->traceId);
        self::assertSame($event->data, $decoded->data);
        self::assertSame($event->time?->format('U'), $decoded->time?->format('U'));
        self::assertSame($event->jsonSerialize(), $decoded->jsonSerialize());
    }

    private function event(?DateTimeImmutable $time): CloudEvent
    {
        return new CloudEvent('evt-1', 'orders-app', 'com.dapr.event.sent', time: $time);
    }

    #[DataProvider('emptyAttributes')]
    public function testAnEventNeedsItsRequiredAttributes(string $id, string $source, string $type, string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("empty '{$name}' attribute");

        new CloudEvent($id, $source, $type);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function emptyAttributes(): iterable
    {
        yield 'id' => ['', 'app', 'test', 'id'];
        yield 'source' => ['1', '', 'test', 'source'];
        yield 'type' => ['1', 'app', '', 'type'];
    }

    public function testAnEmptySubjectIsReceivedButNotSent(): void
    {
        $event = CloudEvent::fromArray(
            ['specversion' => '1.0', 'id' => '1', 'source' => 'app', 'type' => 'test', 'subject' => ''],
        );

        self::assertSame('', $event->subject);
        $this->expectException(LogicException::class);
        $event->jsonSerialize();
    }

    public function testEmptyRequiredEventAttributeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CloudEvent::fromArray(['specversion' => '1.0', 'id' => '', 'source' => 'app', 'type' => 'test']);
    }
}
