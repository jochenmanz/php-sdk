<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Grpc\Internal\MalformedMessage;

/**
 * Reads HPACK header blocks (RFC 7541). It belongs to one connection, whose dynamic table it keeps.
 *
 * The SDK announces a dynamic table of size 0. A server may still use one until it has read that, so it is supported up
 * to the size HTTP/2 starts with.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per representation HPACK defines
final class HeaderDecoder
{
    private const int MAX_TABLE_BYTES = 4096;

    private const array STATIC_TABLE = [
        [':authority',                  ''],
        [':method',                     'GET'],
        [':method',                     'POST'],
        [':path',                       '/'],
        [':path',                       '/index.html'],
        [':scheme',                     'http'],
        [':scheme',                     'https'],
        [':status',                     '200'],
        [':status',                     '204'],
        [':status',                     '206'],
        [':status',                     '304'],
        [':status',                     '400'],
        [':status',                     '404'],
        [':status',                     '500'],
        ['accept-charset',              ''],
        ['accept-encoding',             'gzip, deflate'],
        ['accept-language',             ''],
        ['accept-ranges',               ''],
        ['accept',                      ''],
        ['access-control-allow-origin', ''],
        ['age',                         ''],
        ['allow',                       ''],
        ['authorization',               ''],
        ['cache-control',               ''],
        ['content-disposition',         ''],
        ['content-encoding',            ''],
        ['content-language',            ''],
        ['content-length',              ''],
        ['content-location',            ''],
        ['content-range',               ''],
        ['content-type',                ''],
        ['cookie',                      ''],
        ['date',                        ''],
        ['etag',                        ''],
        ['expect',                      ''],
        ['expires',                     ''],
        ['from',                        ''],
        ['host',                        ''],
        ['if-match',                    ''],
        ['if-modified-since',           ''],
        ['if-none-match',               ''],
        ['if-range',                    ''],
        ['if-unmodified-since',         ''],
        ['last-modified',               ''],
        ['link',                        ''],
        ['location',                    ''],
        ['max-forwards',                ''],
        ['proxy-authenticate',          ''],
        ['proxy-authorization',         ''],
        ['range',                       ''],
        ['referer',                     ''],
        ['refresh',                     ''],
        ['retry-after',                 ''],
        ['server',                      ''],
        ['set-cookie',                  ''],
        ['strict-transport-security',   ''],
        ['transfer-encoding',           ''],
        ['user-agent',                  ''],
        ['vary',                        ''],
        ['via',                         ''],
        ['www-authenticate',            ''],
    ];

    /** @var list<array{string, string}> newest first */
    private array $table = [];

    /**
     * @return array<string, string> a repeated header keeps its last value
     *
     * @throws MalformedMessage when the block is not HPACK
     */
    public function decode(string $block): array
    {
        $headers = [];
        $offset = 0;
        while ($offset < strlen($block)) {
            $byte = ord($block[$offset]);
            if (($byte & 0x80) !== 0) {
                [$name, $value] = $this->entry(self::integer($block, $offset, 7));
                $headers[$name] = $value;
                continue;
            }
            if (($byte & 0xE0) === 0x20) {
                $this->shrink(self::integer($block, $offset, 5));
                continue;
            }
            $indexed = ($byte & 0x40) !== 0;
            $index = self::integer($block, $offset, $indexed ? 6 : 4);
            $name = $index === 0 ? self::text($block, $offset) : $this->entry($index)[0];
            $value = self::text($block, $offset);
            $headers[$name] = $value;
            if ($indexed) {
                $this->table = [[$name, $value], ...$this->table];
                $this->shrink(self::MAX_TABLE_BYTES);
            }
        }

        return $headers;
    }

    /**
     * A header the server is asked not to remember. The SDK sends few headers, so it does not compress them.
     */
    public static function encode(string $name, string $value): string
    {
        return "\x00" . self::length($name) . $name . self::length($value) . $value;
    }

    private static function length(string $text): string
    {
        $rest = strlen($text) - 0x7F;
        if ($rest < 0) {
            return chr(strlen($text));
        }
        $bytes = "\x7F";
        for (; $rest > 0x7F; $rest >>= 7) {
            $bytes .= chr(($rest & 0x7F) | 0x80);
        }

        return $bytes . chr($rest);
    }

    /**
     * @return array{string, string}
     */
    private function entry(int $index): array
    {
        return (
            self::STATIC_TABLE[$index - 1] ?? $this->table[$index - 1 - count(self::STATIC_TABLE)] ?? throw new MalformedMessage(
                "There is no header {$index}",
            )
        );
    }

    private function shrink(int $bytes): void
    {
        $size = 0;
        foreach ($this->table as $position => [$name, $value]) {
            $size += strlen($name) + strlen($value) + 32;
            if ($size > $bytes) {
                $this->table = array_slice($this->table, 0, $position);

                return;
            }
        }
    }

    private static function integer(string $block, int &$offset, int $bits): int
    {
        $limit = (1 << $bits) - 1;
        $value = self::byte($block, $offset) & $limit;
        if ($value < $limit) {
            return $value;
        }
        for ($shift = 0; $shift < 28; $shift += 7) {
            $byte = self::byte($block, $offset);
            $value += ($byte & 0x7F) << $shift;
            if ($byte < 0x80) {
                return $value;
            }
        }

        throw new MalformedMessage('A header number is too long');
    }

    private static function byte(string $block, int &$offset): int
    {
        $byte = ord($block[$offset] ?? throw new MalformedMessage('A header block is cut off'));
        $offset++;

        return $byte;
    }

    private static function text(string $block, int &$offset): string
    {
        $huffman = (ord($block[$offset] ?? "\x00") & 0x80) !== 0;
        $length = self::integer($block, $offset, 7);
        $text = substr($block, $offset, $length);
        if (strlen($text) !== $length) {
            throw new MalformedMessage('A header block is cut off');
        }
        $offset += $length;

        return $huffman ? HuffmanCode::decode($text) : $text;
    }
}
