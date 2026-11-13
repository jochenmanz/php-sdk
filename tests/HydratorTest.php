<?php

use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use PHPUnit\Framework\TestCase;

class HydratorTest extends TestCase
{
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
        $param = $this->createMock(\ReflectionParameter::class);
        $type = $this->createMock(\ReflectionNamedType::class);
        $type->method('isBuiltin')->willReturn(true);
        $param->method('getType')->willReturn($type);

        $this->assertSame('raw', Hydrator::resolveFromParameter($param, 'raw'));
    }

    public function testResolveFromParameterWithClassType(): void
    {
        $param = $this->createMock(\ReflectionParameter::class);
        $type = $this->createMock(\ReflectionNamedType::class);
        $type->method('isBuiltin')->willReturn(false);
        $type->method('getName')->willReturn(HydratableClass::class);
        $param->method('getType')->willReturn($type);

        $result = Hydrator::resolveFromParameter($param, ['name' => 'from-param']);
        $this->assertInstanceOf(HydratableClass::class, $result);
        $this->assertSame('from-param', $result->name);
    }

    public function testResolveFromParameterWithNonArrayData(): void
    {
        $param = $this->createMock(\ReflectionParameter::class);
        $type = $this->createMock(\ReflectionNamedType::class);
        $type->method('isBuiltin')->willReturn(false);
        $type->method('getName')->willReturn(HydratableClass::class);
        $param->method('getType')->willReturn($type);

        $this->expectException(\InvalidArgumentException::class);
        Hydrator::resolveFromParameter($param, 'string-data');
    }

    public function testResolveFromPropertyWithBuiltinType(): void
    {
        $prop = $this->createMock(\ReflectionProperty::class);
        $type = $this->createMock(\ReflectionNamedType::class);
        $type->method('isBuiltin')->willReturn(true);
        $prop->method('getType')->willReturn($type);

        $this->assertSame('raw', Hydrator::resolveFromProperty($prop, 'raw'));
    }

    public function testResolveFromPropertyWithClassType(): void
    {
        $prop = $this->createMock(\ReflectionProperty::class);
        $type = $this->createMock(\ReflectionNamedType::class);
        $type->method('isBuiltin')->willReturn(false);
        $type->method('getName')->willReturn(HydratableClass::class);
        $prop->method('getType')->willReturn($type);

        $result = Hydrator::resolveFromProperty($prop, ['name' => 'from-prop']);
        $this->assertInstanceOf(HydratableClass::class, $result);
        $this->assertSame('from-prop', $result->name);
    }

    public function testResolveFromPropertyWithNonArrayData(): void
    {
        $prop = $this->createMock(\ReflectionProperty::class);
        $type = $this->createMock(\ReflectionNamedType::class);
        $type->method('isBuiltin')->willReturn(false);
        $type->method('getName')->willReturn(HydratableClass::class);
        $prop->method('getType')->willReturn($type);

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
        self::assertEquals(
            new \DateInterval('P2DT3H'),
            Hydrator::resolveFromProperty($intervalProperty, 'P2DT3H'),
        );
    }

    public function testJsonHelperSerializesDateValuesInStableFormats(): void
    {
        $json = JsonHelper::encode([
            'date' => new \DateTimeImmutable('2026-11-09T10:00:00+00:00'),
            'interval' => new \DateInterval('P2DT3H'),
        ]);

        self::assertSame(
            '{"date":"2026-11-09T10:00:00.000000+00:00","interval":"P0Y0M2DT3H0M0S"}',
            $json,
        );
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
        self::assertSame('"RUNNING"', JsonHelper::encode(\Dapr\Workflow\WorkflowStatus::RUNNING));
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
}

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

class ConstructorHydratableClass
{
    public function __construct(
        public readonly string $name,
        public readonly NestedHydratableClass $child,
    ) {}
}

class NestedHydratableClass
{
    public function __construct(public readonly string $value) {}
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

    public function __construct(public readonly string $name) {}
}
