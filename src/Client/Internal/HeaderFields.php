<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/**
 * The header fields of a request, at most one entry per name.
 *
 * @internal
 */
final readonly class HeaderFields
{
    // @mago-expect lint:no-literal-password — the name of the field
    public const string API_TOKEN = 'dapr-api-token';

    /** A token of HTTP, which is what the name of a field and a method have to be. */
    // @mago-expect lint:no-literal-password — a pattern
    public const string TOKEN = '/^[a-zA-Z0-9\'`#$%&*+.^_|~!-]+$/D';
    private const string VALUE = '/^[^\x00-\x08\x0A-\x1F\x7F]*$/D';

    /** cURL writes these from the body it is given. */
    private const array FRAMING = ['content-length' => true, 'expect' => true, 'transfer-encoding' => true];

    /** @var array<string, array{string, list<string>}> names and values by lowercase name */
    private array $fields;

    /**
     * @param array<array-key, mixed> $fields
     * @param ?string $token always sent as it is, whatever a call passes
     */
    public function __construct(
        #[\SensitiveParameter]
        array $fields,
        #[\SensitiveParameter]
        private ?string $token = null,
    ) {
        $this->fields = self::parse($token === null ? $fields : [...$fields, self::API_TOKEN => $token]);
    }

    /**
     * Replaces fields of the same name.
     *
     * @param array<array-key, mixed> $added a value or a list of values per name
     *
     * @throws \InvalidArgumentException when a name or value could break the message
     */
    public function with(#[\SensitiveParameter] array $added): self
    {
        if ($added === []) {
            return $this;
        }
        $fields = self::parse($added);
        if ($this->token !== null) {
            unset($fields[self::API_TOKEN]);
        }

        return clone($this, ['fields' => [...$this->fields, ...$fields]]);
    }

    /**
     * @param array<array-key, mixed> $fields
     *
     * @return array<string, array{string, list<string>}>
     */
    private static function parse(#[\SensitiveParameter] array $fields): array
    {
        $parsed = [];
        // @mago-expect analysis:mixed-assignment — header values are untyped; checked by values()
        foreach ($fields as $name => $value) {
            $name = (string) $name;
            if (preg_match(self::TOKEN, $name) !== 1) {
                throw new \InvalidArgumentException('A header field needs a valid name');
            }
            $key = strtolower($name);
            if (!array_key_exists($key, self::FRAMING)) {
                $parsed[$key] = [$name, self::values($name, $value)];
            }
        }

        return $parsed;
    }

    /**
     * @return list<string>
     */
    private static function values(string $name, #[\SensitiveParameter] mixed $value): array
    {
        $values = [];
        // @mago-expect analysis:mixed-assignment — checked right below
        foreach (is_array($value) ? $value : [$value] as $one) {
            if (!is_scalar($one) || preg_match(self::VALUE, (string) $one) !== 1) {
                throw new \InvalidArgumentException("The value of the header field {$name} is not valid");
            }
            $values[] = trim((string) $one, " \t");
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
     * Only the names: values may be secret, not just the API token.
     *
     * @return list<string>
     */
    public function __debugInfo(): array
    {
        return array_map(static fn(array $field): string => $field[0], array_values($this->fields));
    }

    /**
     * @return list<string>
     */
    public function get(string $lowercaseName): array
    {
        return $this->fields[$lowercaseName][1] ?? [];
    }
}
