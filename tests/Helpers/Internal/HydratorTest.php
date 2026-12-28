<?php

declare(strict_types=1);

namespace Dapr\Tests\Helpers\Internal;

use Closure;
use Dapr\State\StateItem;
use Dapr\Testing\FakeSidecar;
use Dapr\Workflow\WorkflowStatus;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** How values become JSON and are read as the type in `$as`, for which the state store stands here. */
class HydratorTest extends TestCase
{
    /** @return iterable<string, array{mixed}> */
    public static function objects(): iterable
    {
        $line = new OrderLine('book');
        $line->quantity = 3;
        $line->status = WorkflowStatus::Running;
        $order = new Order('o1', $line);
        $order->note = 'gift';
        $order->placedAt = new DateTimeImmutable('2026-11-09T10:00:00.123456+05:30');
        $order->paidOn = new AppDate('2026-11-10T00:00:00+00:00');
        yield 'constructor, properties, nested object, enum and dates' => [$order];
        yield 'enum' => [WorkflowStatus::Running];
        yield 'any object' => [(object) ['name' => 'x', 'list' => [1, 2]]];
        yield 'date' => [new DateTime('2026-11-09T10:00:00+01:00')];
        $negative = new DateInterval('P2DT1S');
        $negative->f = 0.25;
        $negative->invert = 1;
        yield 'negative interval with a fraction' => [$negative];
    }

    #[DataProvider('objects')]
    public function testAnObjectIsReadAsItWasSaved(object $value): void
    {
        self::assertEquals($value, self::reread($value, $value::class));
    }

    public function testClassesDecideHowTheyAreRead(): void
    {
        self::assertSame('made of x', self::reread(['name' => 'x'], WithFactory::class)->name);
        self::assertSame(3, self::reread(['text' => '3'], WithHooks::class)->amount);

        $computed = new WithHooks();
        $computed->amount = 4;
        $read = self::reread($computed, WithHooks::class);
        self::assertSame([4, 8], [$read->amount, $read->double]);
    }

    public function testWhatTheConstructorMakesOfItsArgumentsStays(): void
    {
        $read = self::reread(['code' => 'ab', 'length' => 99, 'label' => 'x'], WithNormalizedCode::class);

        self::assertSame(['AB', 2, 'x'], [$read->code, $read->length, $read->label]);
    }

    public function testDatesAndIntervalsOfOtherAppsAreRead(): void
    {
        $date = '2026-11-09 10:00:00.123456 Europe/Berlin';
        $native = json_decode(json_encode(new DateTimeImmutable($date), JSON_THROW_ON_ERROR), true);

        self::assertSame($date, self::reread($native, AppDate::class)->format('Y-m-d H:i:s.u e'));
        self::assertEquals(new DateTimeImmutable('2026-11-09'), self::reread('2026-11-09', DateTimeInterface::class));
        $interval = self::reread('P1DT2H3M0.000001S', DateInterval::class);
        self::assertSame([1, 2, 3, 0, 0.000001], [$interval->d, $interval->h, $interval->i, $interval->s, $interval->f]);
    }

    #[TestWith(['int', '2', 2])]
    #[TestWith(['string', 2, '2'])]
    #[TestWith(['float', 10, 10.0])]
    #[TestWith(['bool', 1, true])]
    #[TestWith(['array', null, null])]
    #[TestWith(['integer', '2', 2])]
    #[TestWith(['double', 10, 10.0])]
    #[TestWith(['boolean', 1, true])]
    #[TestWith(['object', ['a' => 1], ['a' => 1]])]
    #[TestWith(['\\' . WorkflowStatus::class, 'RUNNING', WorkflowStatus::Running])]
    #[TestWith([WorkflowStatus::class, null, null])]
    public function testARawValueIsConvertedLikeAConstructorParameter(string $as, mixed $value, mixed $expected): void
    {
        self::assertSame($expected, self::reread($value, $as));
    }

    #[TestWith(['int', 'two'])]
    #[TestWith(['int', 1.5])]
    #[TestWith(['string', ['a']])]
    #[TestWith(['array', 'text'])]
    #[TestWith([WorkflowStatus::class, 'unknown'])]
    #[TestWith([DateTimeImmutable::class, 'nope'])]
    #[TestWith([DateTimeImmutable::class, ['day' => 1]], 'a list for a date')]
    #[TestWith([AbstractDate::class, '2026-11-09'], 'an abstract date')]
    #[TestWith([\Countable::class, []], 'an interface')]
    #[TestWith([OrderLine::class, true], 'a switch for an object')]
    #[TestWith([DateInterval::class, 'one hour'])]
    #[TestWith([OrderLine::class, []], 'a constructor parameter is missing')]
    #[TestWith([OrderLine::class, ['name' => []]], 'a constructor parameter of another type')]
    #[TestWith([OrderLine::class, ['name' => 'book', 'quantity' => 1.5]], 'a fraction for a whole number')]
    #[TestWith([Order::class, ['id' => 'o1', 'line' => 'text']], 'text for a nested object')]
    #[TestWith([WithWrongFactory::class, []])]
    #[TestWith(['MisspelledClass', []])]
    public function testAValueThatDoesNotFitTheTypeIsRejected(string $as, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::reread($value, $as);
    }

    public function testTheStoredFormatStaysTheSame(): void
    {
        $shared = (object) ['name' => 'ü'];
        $sidecar = new FakeSidecar();

        $sidecar->client()->state->save('store', new StateItem('key', [
            'date' => new DateTimeImmutable('2026-11-09T10:00:00+00:00'),
            'interval' => new DateInterval('P2DT3H'),
            'status' => WorkflowStatus::Running,
            'twice' => [$shared, $shared],
        ]));

        self::assertSame(
            '[{"key":"key","value":{"date":"2026-11-09T10:00:00.000000+00:00","interval":"P0Y0M2DT3H0M0S",'
            . '"status":"RUNNING","twice":[{"name":"ü"},{"name":"ü"}]}}]',
            $sidecar->requests[0]->body,
        );
    }

    /** @return iterable<string, array{Closure(): mixed}> */
    public static function endlessValues(): iterable
    {
        yield 'object' => [static function (): object {
            $value = new \stdClass();
            $value->self = $value;

            return $value;
        }];
        yield 'JsonSerializable' => [static fn(): object => new class implements \JsonSerializable {
            #[\Override]
            public function jsonSerialize(): array
            {
                return ['again' => $this];
            }
        }];
        yield 'array' => [static function (): array {
            $value = [];
            $value['self'] = &$value;

            return $value;
        }];
    }

    /** @param Closure(): mixed $value */
    #[DataProvider('endlessValues')]
    public function testAValueThatContainsItselfIsRejected(Closure $value): void
    {
        $this->expectException(\JsonException::class);
        self::reread($value(), 'mixed');
    }

    public function testAnIntervalThatHasNoIsoFormIsRejected(): void
    {
        $mixed = new DateInterval('PT1H');
        $mixed->i = -5;
        foreach ([$mixed, DateInterval::createFromDateString('last day of next month')] as $interval) {
            try {
                self::reread($interval, 'mixed');
                self::fail('It would be read as another interval');
            } catch (\JsonException $refused) {
                self::assertStringContainsString('DateInterval', $refused->getMessage());
            }
        }
        $years = self::reread(new DateInterval('P2Y'), DateInterval::class);
        self::assertSame([2, 0], [$years->y, $years->invert]);
    }

    private static function reread(mixed $value, string $as): mixed
    {
        $state = new FakeSidecar()->client()->state;
        $state->save('store', new StateItem('key', $value));

        return $state->get('store', 'key', as: $as)->value;
    }
}

class AppDate extends DateTimeImmutable {}

abstract class AbstractDate extends DateTimeImmutable {}

final class WithNormalizedCode
{
    public string $label = '';
    public readonly int $length;

    public function __construct(
        public string $code,
    ) {
        $this->code = strtoupper($code);
        $this->length = strlen($code);
    }
}

class OrderLine
{
    public int $quantity = 1;
    public ?WorkflowStatus $status = null;
    public WorkflowStatus|string $raw = 'RUNNING';

    public function __construct(
        public readonly string $name,
    ) {}
}

class Order
{
    public string $note = '';
    public ?DateTimeImmutable $placedAt = null;
    public ?AppDate $paidOn = null;

    public function __construct(
        public readonly string $id,
        public readonly OrderLine $line,
    ) {}
}

class WithHooks
{
    public int $amount = 0;
    public int $double {
        get => 2 * $this->amount;
    }
    public string $text {
        set {
            $this->amount = (int) $value;
        }
    }
}

class WithFactory
{
    public string $name = '';

    public static function fromArray(array $data): self
    {
        $made = new self();
        $made->name = "made of {$data['name']}";

        return $made;
    }
}

class WithWrongFactory
{
    public static function fromArray(array $data): \stdClass
    {
        return (object) $data;
    }
}
