<?php

declare(strict_types=1);

namespace Dapr\Tests\PubSub;

use Dapr\PubSub\CloudEvent;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class CloudEventTest extends TestCase
{
    private const array MINIMAL = ['specversion' => '1.0', 'id' => 'a', 'source' => 's', 'type' => 't'];

    public function testAnEventIsSentInTheFormatOfTheSpecification(): void
    {
        $event = new CloudEvent(
            id: 'evt-1',
            source: 'orders-app',
            type: 'order.placed',
            data: ['orderId' => 42],
            dataContentType: 'application/json',
            subject: 'order/42',
            time: new DateTimeImmutable('2020-09-23T06:23:21+00:00'),
            traceId: '00-4bf9-00f0-01',
            topic: 'orders',
            pubsubName: 'pubsub',
        );

        self::assertEquals([
            'specversion' => '1.0',
            'id' => 'evt-1',
            'source' => 'orders-app',
            'type' => 'order.placed',
            'data' => ['orderId' => 42],
            'datacontenttype' => 'application/json',
            'subject' => 'order/42',
            'time' => '2020-09-23T06:23:21Z',
            'traceid' => '00-4bf9-00f0-01',
        ], json_decode(json_encode($event, JSON_THROW_ON_ERROR), true));
        self::assertEquals(self::MINIMAL, new CloudEvent('a', 's', 't')->jsonSerialize());
    }

    public function testADeliveredEventIsRead(): void
    {
        $event = CloudEvent::parse(json_encode([
            ...self::MINIMAL,
            'datacontenttype' => 'text/xml',
            'data' => '<note>hi</note>',
            'subject' => 'order/42',
            'topic' => 'orders',
            'pubsubname' => 'pubsub',
            'traceid' => '00-4bf9-00f0-01',
            'dataschema' => 'https://example.com/note.xsd',
            'expiration' => '2026-11-11T10:00:00Z', // an extension of Dapr
            'tenantid' => 'acme',
        ], JSON_THROW_ON_ERROR));

        self::assertEquals(
            new CloudEvent(
                'a',
                's',
                't',
                '<note>hi</note>',
                'text/xml',
                'order/42',
                null,
                '00-4bf9-00f0-01',
                'orders',
                'pubsub',
                'https://example.com/note.xsd',
                ['expiration' => '2026-11-11T10:00:00Z', 'tenantid' => 'acme'],
            ),
            $event,
        );
    }

    public function testExtensionsAreSentNextToTheOtherAttributes(): void
    {
        $extensions = ['tenantid' => 'acme', 'priority' => 3, 'isreplay' => false, 'nothing' => null];
        $event = new CloudEvent('a', 's', 't', dataSchema: 'https://example.com/order.json', extensions: $extensions);
        $sent = [
            ...self::MINIMAL,
            'dataschema' => 'https://example.com/order.json',
            'tenantid' => 'acme',
            'priority' => 3,
            'isreplay' => false,
        ];

        self::assertEquals($sent, $event->jsonSerialize());
        self::assertEquals($sent, CloudEvent::fromArray($sent)->jsonSerialize(), 'a received event can be published again');
    }

    #[TestWith(['id'])]
    #[TestWith(['data_base64'])]
    #[TestWith(['topic'])]
    public function testAnExtensionCannotReplaceAnAttribute(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'{$name}'");

        new CloudEvent('a', 's', 't', extensions: [$name => 'x']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function readableTimes(): iterable
    {
        yield 'UTC' => ['2020-09-23T06:23:21Z', '2020-09-23T06:23:21.000000'];
        yield 'nanoseconds, as Go writes them' => ['2026-11-10T09:15:30.123456789Z', '2026-11-10T09:15:30.123456'];
        yield 'fraction and offset' => ['2026-11-10T04:15:30.5-05:00', '2026-11-10T09:15:30.500000'];
    }

    #[DataProvider('readableTimes')]
    public function testATimeIsReadAsTheSameInstant(string $time, string $utc): void
    {
        $event = CloudEvent::fromArray([...self::MINIMAL, 'time' => $time]);

        self::assertSame($utc, $event->time?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadableTimes(): iterable
    {
        yield 'a word PHP would accept' => ['now'];
        yield 'date only' => ['2026-11-10'];
        yield 'impossible date' => ['2026-13-45T25:61:61Z'];
        yield 'number' => [1_700_000_000];
    }

    #[DataProvider('unreadableTimes')]
    public function testAnUnreadableTimeDoesNotLoseTheEvent(mixed $time): void
    {
        $event = CloudEvent::fromArray([...self::MINIMAL, 'time' => $time]);

        self::assertSame(['a', null], [$event->id, $event->time]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function sentTimes(): iterable
    {
        yield 'named zone' => ['2020-09-23 06:23:21 UTC', '2020-09-23T06:23:21Z'];
        yield 'fraction' => ['2026-11-10T09:15:30.5Z', '2026-11-10T09:15:30.500000Z'];
        yield 'fraction and offset' => ['2026-11-10T04:15:30.25-05:00', '2026-11-10T04:15:30.250000-05:00'];
    }

    #[DataProvider('sentTimes')]
    public function testATimeIsSentAsRfc3339(string $time, string $expected): void
    {
        self::assertSame($expected, new CloudEvent('a', 's', 't', time: new DateTimeImmutable($time))->jsonSerialize()['time']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function undecodableEvents(): iterable
    {
        yield 'other version' => [['specversion' => '0.3'] + self::MINIMAL, 'spec version 1.0'];
        yield 'no ID' => [array_diff_key(self::MINIMAL, ['id' => 1]), "'id'"];
        yield 'empty source' => [['source' => ''] + self::MINIMAL, "'source'"];
        yield 'type is no text' => [['type' => ['x']] + self::MINIMAL, "'type'"];
        yield 'invalid Base64' => [['data_base64' => '***'] + self::MINIMAL, 'data_base64'];
        yield 'Base64 is no text' => [['data_base64' => 12] + self::MINIMAL, 'data_base64'];
    }

    /** @param array<string, mixed> $raw */
    #[DataProvider('undecodableEvents')]
    public function testWhatIsNoCloudEventIsRefused(array $raw, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        CloudEvent::fromArray($raw);
    }

    public function testAnEmptyAttributeCannotBeSent(): void
    {
        $this->expectException(LogicException::class);

        new CloudEvent('a', 's', 't', dataSchema: '')->jsonSerialize();
    }

    public function testAnEventNeedsAnId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'id'");

        new CloudEvent('', 's', 't');
    }

    public function testAnEventIsAnObject(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must decode to an array');

        CloudEvent::parse('"text"');
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function eventsToForward(): iterable
    {
        $empty = ['subject' => '', 'datacontenttype' => '', 'dataschema' => ''];
        yield 'empty attributes count as missing' => [$empty + self::MINIMAL, self::MINIMAL];
        $false = ['subject' => false, 'datacontenttype' => false, 'dataschema' => false, 'traceid' => false];
        yield 'false counts as missing where text belongs' => [$false + self::MINIMAL, self::MINIMAL];
        $binary = ['data_base64' => base64_encode("\xFF\x00"), 'datacontenttype' => 'image/png'] + self::MINIMAL;
        yield 'binary data' => [$binary, $binary];
        $unusual = ['x_y' => ['nested' => [1.5]], 'UPPER' => 'z', 'traceparent' => ''] + self::MINIMAL;
        yield 'attributes that the specification does not allow' => [$unusual, $unusual];
    }

    /**
     * @param array<string, mixed> $received
     * @param array<string, mixed> $sent
     */
    #[DataProvider('eventsToForward')]
    public function testAReceivedEventCanBePublishedAgain(array $received, array $sent): void
    {
        self::assertEquals($sent, json_decode(json_encode(CloudEvent::fromArray($received), JSON_THROW_ON_ERROR), true));
    }
}
