<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal;

use Dapr\Grpc\Internal\AnyValue;
use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Grpc\Internal\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CodecTest extends TestCase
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
        yield 'empty message' => [[], ''];
        yield 'arbitrary binary bytes' => [['raw' => "\xFF\x00"], '1202ff00'];
        yield 'negative integer' => [['number' => -1], '18ffffffffffffffffff01'];
        yield 'PHP_INT_MIN' => [['number' => PHP_INT_MIN], '1880808080808080808001'];
        yield 'floats' => [['real' => 1.5, 'small' => -0.5], '29000000000000f83f35000000bf'];
        yield 'fixed numbers' => [['fixed' => 1, 'fixed32' => 2], '390100000000000000850102000000'];
        yield 'explicit optional zero' => [['maybe' => 0], '4000'];
        yield 'empty nested message' => [['child' => self::EMPTY], '4a00'];
        yield 'packed repeated ints' => [['numbers' => [1, 300]], '520301ac02'];
        yield 'repeated strings' => [['texts' => ['a', '']], '5a01615a00'];
        yield 'repeated nested messages' => [['children' => [[...self::EMPTY, 'number' => 1], self::EMPTY]], '620218016200'];
        yield 'string-keyed map' => [['names' => ['a' => 'b']], '6a060a0161120162'];
        yield 'text that PHP turns into an integer as a key' => [['names' => ['7' => 'b']], '6a060a0137120162'];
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
        self::assertSame(['a' => 'b'], $codec->decode('All', "\x6A\x08\x18\x01\x0A\x01a\x12\x01b")['names'], 'with an unknown field first');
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
        yield 'zero field' => ["\x00\x00"];
        yield 'wrong wire type' => ["\x08\x00"];
        yield 'map value overrun' => ["\x72\x02\x08\x80\x18\x18\x01"];
        yield 'wrong map key type' => ["\x6a\x02\x08\x00"];
        yield 'truncated string' => ["\x0A\x05abc"];
        yield 'unterminated varint' => ["\x18" . str_repeat("\xFF", 11)];
        yield 'overflowing length' => ["\x0A" . str_repeat("\xFF", 9) . "\x01"];
        yield 'nested message truncated inside a field' => ["\x4A\x02\x18\x80\x01"];
        yield 'truncated fixed number' => ["\x39\x01"];
        yield 'truncated packed list' => ["\x52\x01\x80\x01"];
        yield 'truncated map entry' => ["\x6A\x03\x0A\x05a"];
    }

    /** PHP itself crashes on arrays that are nested too deeply. */
    public function testNestingIsLimited(): void
    {
        self::assertSame(str_repeat('[', 500) . '[]' . str_repeat(']', 500), json_encode(self::nestedLists(500), depth: 600));

        $many = array_fill(0, 2_000, [...self::EMPTY, 'number' => 1]);
        $codec = new Codec(self::MESSAGES);
        self::assertCount(2_000, $codec->decode('All', $codec->encode('All', ['children' => $many]))['children'], 'Neighbours are not nested');

        $this->expectException(MalformedMessage::class);
        self::nestedLists(20_000);
    }

    private static function nestedLists(int $depth): mixed
    {
        $header = static function (int $tag, int $length): string {
            $varint = '';
            for (; $length > 0x7F; $length >>= 7) {
                $varint .= chr(($length & 0x7F) | 0x80);
            }

            return strrev(chr($tag) . $varint . chr($length));
        };
        // Built from the inside out, and therefore reversed
        $reversed = "\x00\x32";
        for ($level = 0; $level < $depth; $level++) {
            $reversed .= $header(0x0A, strlen($reversed));
            $reversed .= $header(0x32, strlen($reversed));
        }

        return AnyValue::decode(['type_url' => 'type.googleapis.com/google.protobuf.Value', 'value' => strrev($reversed)]);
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
        yield 'unknown field' => [['txet' => 'a']];
        yield 'invalid UTF-8 string' => [['text' => "\xFF"]];
        yield 'int for string field' => [['text' => 5]];
        yield 'string for int field' => [['number' => '5']];
        yield 'scalar for repeated field' => [['numbers' => 5]];
        yield 'scalar for nested message' => [['child' => 'x']];
    }

    public function testTheLastOneofMemberWinsOnDecodeAndEncodingRejectsConflicts(): void
    {
        $codec = new Codec();
        $item = $codec->decode('WorkItem', "\x0a\x00\x12\x00\x32\x00");
        self::assertSame(['completionToken' => '', 'healthPing' => []], $item);
        $this->expectException(InvalidArgumentException::class);
        $codec->encode('WorkItem', ['workflowRequest' => [], 'activityRequest' => []]);
    }

    public function testTheSchemaIsWhatTheProtosSay(): void
    {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/generate-grpc-schema.php') . ' --print', $output, $status);

        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            dirname(__DIR__, 3) . '/src/Grpc/Internal/Schema.php',
            implode("\n", $output) . "\n",
            'Run php scripts/generate-grpc-schema.php',
        );
        foreach (Schema::RPCS as [$request, $response]) {
            self::assertSame('', new Codec()->encode($request, []));
            self::assertIsArray(new Codec()->decode($response, ''));
        }
    }
}
