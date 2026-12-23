<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/**
 * Header fields of a {@see DirectRequest}: no two of the same name, and none that decides how the message is framed or
 * where it goes.
 *
 * @internal
 */
// @mago-expect lint:kan-defect — one guard per rule that a field has to keep
final readonly class HeaderFields
{
    private const string NAME = '/^[a-zA-Z0-9\'`#$%&*+.^_|~!-]+$/D';
    private const string VALUE = '/^(?![ \t])[^\x00-\x08\x0A-\x1F\x7F]*(?<![ \t])$/D';

    private const array FRAMING = [
        'accept-encoding' => true,
        'connection' => true,
        'content-length' => true,
        'expect' => true,
        'host' => true,
        'proxy-authorization' => true,
        'te' => true,
        'trailer' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
    ];

    /**
     * @param array<string, array{string, list<string>}> $fields names and values by lowercase name
     */
    private function __construct(
        #[\SensitiveParameter]
        private array $fields,
    ) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Replaces fields of the same name, except the API token: the one of the client wins over one passed with a call.
     *
     * @return self|null `null` when Guzzle has to handle a field
     */
    public function with(#[\SensitiveParameter] mixed $added): ?self
    {
        if ($added === []) {
            return $this;
        }
        if (!is_array($added)) {
            return null;
        }
        $fields = $this->fields;
        // @mago-expect analysis:mixed-assignment — headers are untyped; checked by values()
        foreach ($added as $name => $value) {
            $key = strtolower((string) $name);
            $values = self::values($value);
            if ($values === null || array_key_exists($key, self::FRAMING) || preg_match(self::NAME, $key) !== 1) {
                return null;
            }
            $fields[$key] = [(string) $name, $values];
        }
        if (array_key_exists(TokenGuard::HEADER, $this->fields)) {
            $fields[TokenGuard::HEADER] = $this->fields[TokenGuard::HEADER];
        }

        return new self($fields);
    }

    /**
     * @return list<string>|null
     */
    private static function values(#[\SensitiveParameter] mixed $value): ?array
    {
        $values = [];
        // @mago-expect analysis:mixed-assignment — headers are untyped; checked right below
        foreach (is_array($value) ? $value : [$value] as $one) {
            if (!is_string($one) || preg_match(self::VALUE, $one) !== 1) {
                return null;
            }
            $values[] = $one;
        }

        return $values;
    }

    /**
     * @return list<string> as cURL takes them
     */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->fields as [$name, $values]) {
            foreach ($values as $value) {
                $lines[] = $value === '' ? "{$name};" : "{$name}: {$value}";
            }
        }

        return $lines;
    }

    /**
     * @return array<string, list<string>>
     */
    public function toPsr(): array
    {
        $headers = [];
        foreach ($this->fields as [$name, $values]) {
            $headers[$name] = $values;
        }

        return $headers;
    }
}
