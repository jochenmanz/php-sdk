<?php

declare(strict_types=1);

namespace Dapr\Tests\Helpers\Internal;

use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class HydratorTest extends TestCase
{
    public function testAnObjectWithAComputedPropertyCanBeReadBack(): void
    {
        $line = new class {
            public int $price = 0;
            public int $gross {
                get => 2 * $this->price;
            }
        };
        $line->price = 4;

        $read = Hydrator::hydrate($line::class, JsonHelper::decode(JsonHelper::encode($line)));

        self::assertSame([4, 8], [$read->price, $read->gross]);
    }

    public function testAPropertyThatOnlyItsHookStoresIsStillSet(): void
    {
        $class = (new class {
            public int $amount = 0;
            public string $text {
                set {
                    $this->amount = (int) $value;
                }
            }
        })::class;

        self::assertSame(3, Hydrator::hydrate($class, ['text' => '3'])->amount);
    }

    public function testHydratesBackedEnumsInNestedDtosAndDirectly(): void
    {
        $result = Hydrator::hydrateFromArray(ConstructorHydratableClass::class, [
            'name' => 'parent',
            'child' => ['value' => 'nested', 'status' => 'RUNNING', 'rawStatus' => 'RUNNING'],
        ]);

        self::assertSame(\Dapr\Workflow\WorkflowStatus::Running, $result->child->status);
        self::assertSame('RUNNING', $result->child->rawStatus);
        self::assertSame(\Dapr\Workflow\WorkflowStatus::Running, Hydrator::hydrate(
            \Dapr\Workflow\WorkflowStatus::class,
            'RUNNING',
        ));
        self::assertNull(Hydrator::hydrate(\Dapr\Workflow\WorkflowStatus::class, null));
    }

    public function testRejectsUnknownEnumBackingValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Hydrator::hydrate(\Dapr\Workflow\WorkflowStatus::class, 'unknown');
    }

    public function testRejectsEnumBackingValueOfWrongType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Hydrator::hydrate(NumericStringStatus::class, 1);
    }

    public function testHydratesConcreteDateSubclassFromStringAndLegacyArray(): void
    {
        $date = '2026-11-09T10:00:00.123456+05:30';
        $result = Hydrator::hydrateFromArray(ConcreteDateFixture::class, ['date' => $date]);

        self::assertEquals(new ConcreteHydrationDate($date), $result->date);
        self::assertEquals(
            new ConcreteHydrationDate($date),
            Hydrator::hydrate(ConcreteHydrationDate::class, ['date' => $date]),
        );
        self::assertEquals(new DateTimeImmutable($date), Hydrator::hydrate(DateTimeInterface::class, $date));
        self::assertEquals(new DateTime($date), Hydrator::hydrate(DateTime::class, $date));
    }

    public function testHydratesNativeDateJsonWithItsStoredTimezone(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            foreach (['2026-11-09 10:00:00.123456 Europe/Berlin', '+10000-11-09 10:00:00.123456 Europe/Berlin'] as $date) {
                $original = new ConcreteHydrationDate($date);
                $legacy = json_decode(json_encode($original, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
                $restored = Hydrator::hydrate(ConcreteHydrationDate::class, $legacy);

                self::assertInstanceOf(ConcreteHydrationDate::class, $restored);
                self::assertSame($original->format('U.u e'), $restored->format('U.u e'));
            }
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function testHydrateFromArrayWithFromArray(): void
    {
        $result = Hydrator::hydrateFromArray(HydratableClass::class, ['name' => 'test']);
        $this->assertInstanceOf(HydratableClass::class, $result);
        $this->assertSame('test', $result->name);
    }

    public function testHydrateFromArrayWithoutFromArrayUsesPublicProperties(): void
    {
        $result = Hydrator::hydrateFromArray(\stdClass::class, ['name' => 'hydrated']);

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertSame('hydrated', $result->name);
    }

    public function testResolveFromParameterWithBuiltinType(): void
    {
        $param = new \ReflectionParameter([HydrationTypes::class, '__construct'], 'raw');

        $this->assertSame('raw', Hydrator::resolveFromParameter($param, 'raw'));
    }

    public function testResolveFromParameterWithClassType(): void
    {
        $param = new \ReflectionParameter([HydrationTypes::class, '__construct'], 'object');

        $result = Hydrator::resolveFromParameter($param, ['name' => 'from-param']);
        $this->assertInstanceOf(HydratableClass::class, $result);
        $this->assertSame('from-param', $result->name);
    }

    public function testResolveFromParameterWithNonArrayData(): void
    {
        $param = new \ReflectionParameter([HydrationTypes::class, '__construct'], 'object');

        $this->expectException(\InvalidArgumentException::class);
        Hydrator::resolveFromParameter($param, 'string-data');
    }

    public function testResolveFromPropertyWithBuiltinType(): void
    {
        $prop = new \ReflectionProperty(HydrationTypes::class, 'raw');

        $this->assertSame('raw', Hydrator::resolveFromProperty($prop, 'raw'));
    }

    public function testResolveFromPropertyWithClassType(): void
    {
        $prop = new \ReflectionProperty(HydrationTypes::class, 'object');

        $result = Hydrator::resolveFromProperty($prop, ['name' => 'from-prop']);
        $this->assertInstanceOf(HydratableClass::class, $result);
        $this->assertSame('from-prop', $result->name);
    }

    public function testResolveFromPropertyWithNonArrayData(): void
    {
        $prop = new \ReflectionProperty(HydrationTypes::class, 'object');

        $this->expectException(\InvalidArgumentException::class);
        Hydrator::resolveFromProperty($prop, 'string-data');
    }

    public function testHydrateFromArraySupportsConstructorBasedDto(): void
    {
        $result = Hydrator::hydrateFromArray(ConstructorHydratableClass::class, [
            'name' => 'nested',
            'child' => ['value' => 'hydrated'],
        ]);

        self::assertInstanceOf(ConstructorHydratableClass::class, $result);
        self::assertSame('nested', $result->name);
        self::assertSame('hydrated', $result->child->value);
    }

    public function testResolveFromPropertyConvertsDateTimeAndDateIntervalScalars(): void
    {
        $dateProperty = new \ReflectionProperty(DateHydrationFixture::class, 'date');
        $intervalProperty = new \ReflectionProperty(DateHydrationFixture::class, 'interval');

        self::assertEquals(
            new \DateTimeImmutable('2026-11-09T10:00:00+00:00'),
            Hydrator::resolveFromProperty($dateProperty, '2026-11-09T10:00:00+00:00'),
        );
        self::assertEquals(new \DateInterval('P2DT3H'), Hydrator::resolveFromProperty($intervalProperty, 'P2DT3H'));
    }

    public function testJsonHelperSerializesDateValuesInStableFormats(): void
    {
        $json = JsonHelper::encode([
            'date' => new \DateTimeImmutable('2026-11-09T10:00:00+00:00'),
            'interval' => new \DateInterval('P2DT3H'),
        ]);

        self::assertSame('{"date":"2026-11-09T10:00:00.000000+00:00","interval":"P0Y0M2DT3H0M0S"}', $json);
    }

    public function testConstructorDtoAlsoHydratesRemainingProperties(): void
    {
        $result = Hydrator::hydrateFromArray(MixedConstructorDto::class, [
            'name' => 'saved',
            'description' => 'persisted',
            'child' => ['value' => 'nested'],
        ]);
        self::assertSame('saved', $result->name);
        self::assertSame('persisted', $result->description);
        self::assertSame('nested', $result->child->value);
    }

    public function testJsonPreservesNativeEnumRepresentation(): void
    {
        self::assertSame('"RUNNING"', JsonHelper::encode(\Dapr\Workflow\WorkflowStatus::Running));
    }

    public function testJsonRejectsObjectCycles(): void
    {
        $value = new \stdClass();
        $value->self = $value;
        $this->expectException(\JsonException::class);
        JsonHelper::encode($value);
    }

    public function testJsonRejectsArrayCycles(): void
    {
        $value = [];
        $value['self'] = &$value;
        $this->expectException(\JsonException::class);
        JsonHelper::encode($value);
    }

    public function testJsonAllowsSharedNonCyclicObjects(): void
    {
        $value = (object) ['name' => 'shared'];
        self::assertSame('[{"name":"shared"},{"name":"shared"}]', JsonHelper::encode([$value, $value]));
    }

    public function testJsonRejectsSerializableCycles(): void
    {
        $value = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['self' => $this];
            }
        };
        $this->expectException(\JsonException::class);
        JsonHelper::encode($value);
    }

    public function testJsonRejectsExcessiveDepth(): void
    {
        $value = 'leaf';
        for ($i = 0; $i < 130; $i++) {
            $value = [$value];
        }
        $this->expectException(\JsonException::class);
        JsonHelper::encode($value);
    }

    public function testTemporalValuesRoundTripWithoutLosingPrecisionOrSign(): void
    {
        $date = new \DateTimeImmutable('2026-11-09T10:00:00.123456+05:30');
        $interval = new \DateInterval('P2DT1S');
        $interval->f = 0.25;
        $interval->invert = 1;
        $decoded = JsonHelper::decode(JsonHelper::encode(['date' => $date, 'interval' => $interval]));
        $result = Hydrator::hydrateFromArray(DateHydrationFixture::class, $decoded);
        self::assertEquals($date, $result->date);
        self::assertSame(1, $result->interval->invert);
        self::assertSame(0.25, $result->interval->f);
        self::assertSame(2, $result->interval->d);
        self::assertSame(1, $result->interval->s);
    }

    public function testDurationStringsKeepSignAndFraction(): void
    {
        $negative = Hydrator::hydrate(\DateInterval::class, '-PT1.5S');
        self::assertSame(1, $negative->invert);
        self::assertSame(1, $negative->s);
        self::assertSame(0.5, $negative->f);

        $micro = Hydrator::hydrate(\DateInterval::class, 'P1DT2H3M0.000001S');
        self::assertSame(0, $micro->invert);
        self::assertSame([1, 2, 3, 0], [$micro->d, $micro->h, $micro->i, $micro->s]);
        self::assertSame(0.000001, $micro->f);

        $whole = Hydrator::hydrate(\DateInterval::class, 'PT90S');
        self::assertSame(0.0, $whole->f);
        self::assertSame(90, $whole->s);
    }

    public function testMalformedDurationStringIsRejected(): void
    {
        $this->expectException(\Exception::class);
        Hydrator::hydrate(\DateInterval::class, 'one hour');
    }

    public function testUnknownHydrationTargetIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Hydrator::hydrate('MisspelledResponseClass', []);
    }

    public function testAWholeNumberHydratesToAFloatWhenAFloatIsAskedFor(): void
    {
        self::assertSame(10.0, \Dapr\Helpers\Internal\Hydrator::hydrate('float', 10));
        self::assertSame(10, \Dapr\Helpers\Internal\Hydrator::hydrate('int', 10));
    }

    public function testARawTypeIsConvertedLikeAConstructorParameter(): void
    {
        self::assertSame(2, Hydrator::hydrate('int', '2'));
        self::assertSame('2', Hydrator::hydrate('string', 2));
        self::assertSame(1.5, Hydrator::hydrate('float', '1.5'));
        self::assertTrue(Hydrator::hydrate('bool', 1));
        self::assertNull(Hydrator::hydrate('int', null));
        self::assertNull(Hydrator::hydrate('array', null));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['int', 'two'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['int', 1.5])]
    #[\PHPUnit\Framework\Attributes\TestWith(['string', ['a']])]
    #[\PHPUnit\Framework\Attributes\TestWith(['array', 'text'])]
    #[\PHPUnit\Framework\Attributes\TestWith([HydratesToAnotherClass::class, []])]
    #[\PHPUnit\Framework\Attributes\TestWith([IntervalOfTheApp::class, 'PT1H'])]
    #[\PHPUnit\Framework\Attributes\TestWith([DateOfTheApp::class, '2026-01-01'])]
    #[\PHPUnit\Framework\Attributes\TestWith([\DateTimeImmutable::class, 'nope'])]
    #[\PHPUnit\Framework\Attributes\TestWith([\DateTimeImmutable::class, ['id' => 1]])]
    #[\PHPUnit\Framework\Attributes\TestWith([HydrationTypes::class, ['raw' => []]])]
    public function testAValueThatDoesNotFitTheTypeIsRejected(string $type, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Hydrator::hydrate($type, $value);
    }
}

class HydratesToAnotherClass
{
    public static function fromArray(array $data): \stdClass
    {
        return (object) $data;
    }
}

class IntervalOfTheApp extends \DateInterval {}

interface DateOfTheApp extends \DateTimeInterface {}

class HydratableClass
{
    public string $name = '';

    public static function fromArray(array $data): self
    {
        $obj = new self();
        $obj->name = $data['name'] ?? '';
        return $obj;
    }
}

class HydrationTypes
{
    public function __construct(
        public string $raw,
        public HydratableClass $object,
    ) {}
}

class ConstructorHydratableClass
{
    public function __construct(
        public readonly string $name,
        public readonly NestedHydratableClass $child,
    ) {}
}

class NestedHydratableClass
{
    public function __construct(
        public readonly string $value,
        public readonly ?\Dapr\Workflow\WorkflowStatus $status = null,
        public readonly \Dapr\Workflow\WorkflowStatus|string|null $rawStatus = null,
    ) {}
}

enum NumericStringStatus: string
{
    case Ready = '1';
}

class ConcreteHydrationDate extends DateTimeImmutable {}

class ConcreteDateFixture
{
    public ConcreteHydrationDate $date;
}

class DateHydrationFixture
{
    public \DateTimeImmutable $date;
    public \DateInterval $interval;
}

class MixedConstructorDto
{
    public string $description = 'default';
    public NestedHydratableClass $child;

    public function __construct(
        public readonly string $name,
    ) {}
}
