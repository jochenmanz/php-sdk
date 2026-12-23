<?php

declare(strict_types=1);

use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Grpc\Internal\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GrpcCodecTest extends TestCase
{
    private const array MESSAGES = [
        'All' => [
            1 => ['text', 'string', ''],
            2 => ['raw', 'bytes', ''],
            3 => ['number', 'int', ''],
            4 => ['flag', 'bool', ''],
            5 => ['real', 'double', ''],
            6 => ['small', 'float', ''],
            7 => ['fixed', 'fixed64', ''],
            8 => ['maybe', 'int', 'optional'],
            9 => ['child', '@All', 'optional'],
            10 => ['numbers', 'int', 'list'],
            11 => ['texts', 'string', 'list'],
            12 => ['children', '@All', 'list'],
            13 => ['names', 'string', 'string'],
            14 => ['byNumber', '@All', 'int'],
            16 => ['fixed32', 'fixed32', ''],
        ],
    ];

    private const array EMPTY = [
        'text' => '',
        'raw' => '',
        'number' => 0,
        'flag' => false,
        'real' => 0.0,
        'small' => 0.0,
        'fixed' => 0,
        'numbers' => [],
        'texts' => [],
        'children' => [],
        'names' => [],
        'byNumber' => [],
        'fixed32' => 0,
    ];

    /**
     * The bytes are what protoc encodes for the same values.
     *
     * @param array<string, mixed> $value
     */
    #[DataProvider('encodings')]
    public function testValuesAreEncodedAsProtobufDoes(array $value, string $hex): void
    {
        $codec = new Codec(self::MESSAGES);

        self::assertSame($hex, bin2hex($codec->encode('All', $value)));
        self::assertEquals([...self::EMPTY, ...$value], $codec->decode('All', (string) hex2bin($hex)));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function encodings(): iterable
    {
        yield 'nothing' => [[], ''];
        yield 'text' => [['text' => 'ü'], '0a02c3bc'];
        yield 'bytes that are no text' => [['raw' => "\xFF\x00"], '1202ff00'];
        yield 'a number of two bytes' => [['number' => 300], '18ac02'];
        yield 'a negative number' => [['number' => -1], '18ffffffffffffffffff01'];
        yield 'the largest number' => [['number' => PHP_INT_MAX], '18ffffffffffffffff7f'];
        yield 'the smallest number' => [['number' => PHP_INT_MIN], '1880808080808080808001'];
        yield 'true' => [['flag' => true], '2001'];
        yield 'floats' => [['real' => 1.5, 'small' => -0.5], '29000000000000f83f35000000bf'];
        yield 'fixed numbers' => [['fixed' => 1, 'fixed32' => 2], '390100000000000000850102000000'];
        yield 'an optional zero is sent' => [['maybe' => 0], '4000'];
        yield 'an empty child is sent' => [['child' => self::EMPTY], '4a00'];
        yield 'a packed list' => [['numbers' => [1, 300]], '520301ac02'];
        yield 'a list of texts' => [['texts' => ['a', '']], '5a01615a00'];
        yield 'children' => [['children' => [[...self::EMPTY, 'number' => 1], self::EMPTY]], '620218016200'];
        yield 'a map' => [['names' => ['a' => 'b']], '6a060a0161120162'];
        yield 'a map by number' => [['byNumber' => [7 => [...self::EMPTY, 'flag' => true]]], '7206080712022001'];
    }

    public function testFieldsMayComeInAnyOrderAndUnknownOnesAreSkipped(): void
    {
        $codec = new Codec(self::MESSAGES);
        // Unknown fields of every wire type, a repeated scalar whose last value counts, and an unpacked list
        $bytes = "\xA0\x06\x01" . "\xA1\x06" . str_repeat('x', 8) . "\xA2\x06\x02xx" . "\xA5\x06xxxx"
            . "\x18\x01" . "\x50\x05\x50\x06" . "\x18\x02";

        self::assertSame([...self::EMPTY, 'number' => 2, 'numbers' => [5, 6]], $codec->decode('All', $bytes));
        self::assertSame('0a0161' . '1802', bin2hex($codec->encode('All', ['number' => 2, 'text' => 'a', 'maybe' => null])));
        // A map entry may leave out its key and its value
        self::assertSame(['' => ''], $codec->decode('All', "\x6A\x00")['names']);
        self::assertEquals([0 => self::EMPTY], $codec->decode('All', "\x72\x00")['byNumber']);
    }

    #[DataProvider('malformed')]
    public function testBytesThatAreNoMessageAreRefused(string $bytes): void
    {
        $this->expectException(MalformedMessage::class);

        new Codec(self::MESSAGES)->decode('All', $bytes);
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'a text that is cut off' => ["\x0A\x05abc"];
        yield 'a number that is cut off' => ["\x18\x80"];
        yield 'a number that never ends' => ["\x18" . str_repeat("\xFF", 11)];
        yield 'a length that overflows' => ["\x0A" . str_repeat("\xFF", 9) . "\x01"];
        yield 'a double that is cut off' => ["\x29abc"];
        yield 'a child that ends inside a field' => ["\x4A\x02\x18\x80\x01"];
        yield 'a map entry that is cut off' => ["\x6A\x03\x0A\x05a"];
        yield 'an unknown wire type' => ["\x1B"];
        yield 'an unknown field that is cut off' => ["\xA1\x06xx"];
    }

    /**
     * @param array<string, mixed> $value
     */
    #[DataProvider('misfits')]
    public function testAValueThatDoesNotFitIsRefused(array $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Codec(self::MESSAGES)->encode('All', $value);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function misfits(): iterable
    {
        yield 'no field of the message' => [['txet' => 'a']];
        yield 'a text that is not UTF-8' => [['text' => "\xFF"]];
        yield 'a number for a text' => [['text' => 5]];
        yield 'a text for a number' => [['number' => '5']];
        yield 'a scalar for a list' => [['numbers' => 5]];
        yield 'a scalar for a child' => [['child' => 'x']];
    }

    public function testTheSchemaIsWhatTheProtosSay(): void
    {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/generate-grpc-schema.php') . ' --print', $output, $status);

        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            dirname(__DIR__) . '/src/Grpc/Internal/Schema.php',
            implode("\n", $output) . "\n",
            'Run php scripts/generate-grpc-schema.php',
        );
        foreach (Schema::RPCS as [$request, $response]) {
            self::assertSame('', new Codec()->encode($request, []));
            self::assertIsArray(new Codec()->decode($response, ''));
        }
    }
}
