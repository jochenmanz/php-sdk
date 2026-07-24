<?php

require_once __DIR__.'/Fixtures/TestObj.php';
require_once __DIR__.'/Fixtures/Serialization.php';

use Dapr\Serialization\Attributes\AlwaysObject;
use Dapr\Serialization\ISerializer;
use Dapr\Serialization\Serializer;
use Dapr\Serialization\Serializers\ISerialize;
use Fixtures\TestObj;
use PHPUnit\Framework\Attributes\DataProvider;

class ASpecialType implements ISerialize
{
    public $hello = 'world';

    public function serialize(mixed $value, ISerializer $serializer): mixed
    {
        return $value->hello;
    }
}

/**
 * Class SerializerTest
 * @covers Dapr\Serialization\Serializer
 */
final class SerializerTest extends DaprTests
{
    public static function generateSerializer(): array
    {
        $obj      = new TestObj();
        $obj->foo = 'bar';
        $obj->bar = 'baz';

        $nested      = new TestObj();
        $nested->foo = 'bar';
        $nested->a   = new DateInterval('PT10M');

        $otherSdk = get_example_object();

        $empty = new class {
            public $emptyArray = [];
            #[AlwaysObject]
            public $emptyObj = [];
        };

        $falsyObj = new class {
            public $emptyString = '';
            public $false = false;
        };

        $emptyClassAsarray = new class {
        };
        $emptyClassAsObj   = new #[AlwaysObject] class {
        };

        return [
            'Value'                 => ['a', '"a"'],
            'Array'                 => [
                ['a', 'b'],
                <<<JSON
[
    "a",
    "b"
]
JSON
                ,
            ],
            'Type'                  => [
                $obj,
                <<<JSON
{
    "foo": "bar",
    "bar": "baz"
}
JSON
                ,
            ],
            'Custom'                => [new ASpecialType(), '"world"'],
            'DateInterval'          => [new DateInterval('PT5M'), '"PT5M"'],
            'Nested'                => [
                $nested,
                <<<JSON
{
    "foo": "bar",
    "a": "PT10M"
}
JSON
                ,
            ],
            'ComplexType'           => [$otherSdk, get_example_json()],
            'Empty'                 => [
                $empty,
                <<<JSON
{
    "emptyArray": [],
    "emptyObj": {}
}
JSON
                ,
            ],
            'Empty Class as Array'  => [$emptyClassAsarray, '[]'],
            'Empty Class as Object' => [$emptyClassAsObj, '{}'],
            'Falsy values'          => [
                $falsyObj,
                <<<JSON
{
    "emptyString": "",
    "false": false
}
JSON
                ,
            ],
        ];
    }

    #[DataProvider('generateSerializer')]
    public function testSerializer($value, $expected)
    {
        $serializer = $this->container->get(Serializer::class);
        $serialized = $serializer->asJson($value, JSON_PRETTY_PRINT);
        $this->assertSame($expected, $serialized);
    }

    public function testException()
    {
        $serializer = $this->container->get(Serializer::class);
        $serialized = $serializer->asArray(new Exception('testing'));
        $this->assertSame(
            [
                'message'   => 'testing',
                'errorCode' => 'Exception',
                'file'      => __FILE__,
                'line'      => 128,
                'inner'     => null,
            ],
            $serialized
        );
    }
}
