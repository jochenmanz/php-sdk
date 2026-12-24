<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\Actors\Actor;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\TopicEvent;
use Dapr\Exceptions\MalformedPayload;
use Dapr\PubSub\CloudEvent;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

enum OrderStatus: string
{
    case Paid = 'paid';
}

final readonly class PlacedOrder
{
    public function __construct(
        public string $id,
        public int $quantity = 1,
        public ?DateTimeImmutable $placedAt = null,
    ) {}
}

/**
 * `dataAs()` of the callback events. `HydratorTest` covers which values fit which types.
 */
final class EventPayloadTest extends CallbackTestCase
{
    public function testEveryCallbackEventBuildsItsPayloadAsAClass(): void
    {
        $data = ['id' => 'o-1', 'quantity' => 3, 'placedAt' => '2026-01-02T03:04:05Z'];
        $expected = new PlacedOrder('o-1', 3, new DateTimeImmutable('2026-01-02T03:04:05Z'));

        foreach ([
            new TopicEvent('bus', 'orders', new CloudEvent('1', 'shop', 'order', $data)),
            new JobEvent('job', $data, ''),
            new BindingEvent('cron', $data, '', null),
            new InvocationEvent('order', 'POST', $data, '', null),
        ] as $event) {
            self::assertEquals($expected, $event->dataAs(PlacedOrder::class), $event::class);
        }
    }

    public function testAPayloadMayBeAnEnumOrADate(): void
    {
        self::assertSame(OrderStatus::Paid, new JobEvent('job', 'paid', '')->dataAs(OrderStatus::class));
        self::assertEquals(
            new DateTimeImmutable('2026-01-02T03:04:05Z'),
            new JobEvent('job', '2026-01-02T03:04:05Z', '')->dataAs(DateTimeInterface::class),
        );
    }

    /** @return iterable<string, array{mixed}> */
    public static function misfits(): iterable
    {
        yield 'no payload' => [null];
        yield 'missing field' => [['quantity' => 1]];
        yield 'unreadable date' => [['id' => '1', 'placedAt' => 'yesterdayish?']];
    }

    #[DataProvider('misfits')]
    public function testAPayloadThatDoesNotFitTheClassIsMalformed(mixed $data): void
    {
        $this->expectException(MalformedPayload::class);
        $this->expectExceptionMessage(PlacedOrder::class);

        new JobEvent('job', $data, '')->dataAs(PlacedOrder::class);
    }

    /** @return iterable<string, array{string}> */
    public static function unbuildableTypes(): iterable
    {
        yield 'missing class' => ['App\Missing'];
        yield 'abstract class' => [Actor::class];
    }

    #[DataProvider('unbuildableTypes')]
    public function testATypeThatCannotBeBuiltIsTheAppsMistakeNotThePayloads(string $type): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JobEvent('job', [], '')->dataAs($type);
    }

    public function testAnInvocationWithABodyThatDoesNotFitAnswers400WithoutNamingClasses(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->invocation(
            'orders',
            static fn(InvocationEvent $call): string => $call->dataAs(PlacedOrder::class)->id,
        ));

        $refused = $handler->handle($this->request('POST', '/orders', '{"quantity":1}'));

        self::assertSame(400, $refused->getStatusCode());
        self::assertStringNotContainsString('PlacedOrder', (string) $refused->getBody());
        self::assertSame('warning', $this->logger->records[0][0]);
        self::assertStringContainsString('PlacedOrder', $this->logger->records[0][2]['message']);
    }
}
