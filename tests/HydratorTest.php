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
            '{"date":"2026-11-09T10:00:00.000+00:00","interval":"P0Y0M2DT3H0M0S"}',
            $json,
        );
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
