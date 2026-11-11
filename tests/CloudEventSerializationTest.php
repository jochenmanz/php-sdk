<?php

declare(strict_types=1);

use Dapr\PubSub\CloudEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Encoding of CloudEvents: `time` is a valid RFC 3339 timestamp that decoding reads back as the same instant.
 */
class CloudEventSerializationTest extends TestCase
{
    private const RFC3339 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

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
        $event = $this->event(new DateTimeImmutable('2020-09-23T06:23:21+00:00'));
        $event->data_content_type = 'application/json';
        $event->subject = 'order/42';
        $event->trace_id = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $event->data = ['orderId' => 42];

        $decoded = CloudEvent::fromArray($event->jsonSerialize());

        self::assertSame($event->id, $decoded->id);
        self::assertSame($event->source, $decoded->source);
        self::assertSame($event->type, $decoded->type);
        self::assertSame($event->data_content_type, $decoded->data_content_type);
        self::assertSame($event->subject, $decoded->subject);
        self::assertSame($event->trace_id, $decoded->trace_id);
        self::assertSame($event->data, $decoded->data);
        self::assertSame($event->time?->format('U'), $decoded->time?->format('U'));
        self::assertSame($event->jsonSerialize(), $decoded->jsonSerialize());
    }

    private function event(?DateTimeImmutable $time): CloudEvent
    {
        $event = new CloudEvent();
        $event->id = 'evt-1';
        $event->source = 'orders-app';
        $event->type = 'com.dapr.event.sent';
        $event->time = $time;

        return $event;
    }
}
