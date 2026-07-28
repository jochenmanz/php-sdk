<?php

use Dapr\Helpers\Hydrator;
use PHPUnit\Framework\TestCase;

class HydratorTest extends TestCase
{
    public function testHydrateFromArrayWithFromArray(): void
    {
        $result = Hydrator::hydrateFromArray(HydratableClass::class, ['name' => 'test']);
        $this->assertInstanceOf(HydratableClass::class, $result);
        $this->assertSame('test', $result->name);
    }

    public function testHydrateFromArrayWithoutFromArrayThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement a static fromArray() method');
        Hydrator::hydrateFromArray(\stdClass::class, []);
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

        $this->assertSame('string-data', Hydrator::resolveFromParameter($param, 'string-data'));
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

        $this->assertSame('string-data', Hydrator::resolveFromProperty($prop, 'string-data'));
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
