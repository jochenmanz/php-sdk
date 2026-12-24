<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Internal\Hydrator;

/**
 * Single entry from a bulk state read. Missing keys have `$found === false`; keys that failed to load populate
 * `$error` instead of `$value`.
 */
final readonly class BulkStateItem
{
    /**
     * @internal
     *
     * @param mixed $value the value decoded from JSON
     */
    public function __construct(
        public string $key,
        public mixed $value = null,
        public ?string $etag = null,
        public bool $found = false,
        public ?string $error = null,
    ) {}

    /**
     * Hydrates the value into a class or a raw type such as `int`, like the `$as` parameter of client read methods.
     *
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $type
     *
     * @return ($type is 'mixed' ? mixed : ($type is 'array' ? array<array-key, mixed>|null : ($type is 'string' ? string|null : ($type is 'int' ? int|null : ($type is 'float' ? float|null : ($type is 'bool' ? bool|null : T|null))))))
     *
     * @throws \InvalidArgumentException when the value does not fit the type
     */
    public function valueAs(string $type): mixed
    {
        return Hydrator::hydrate($type, $this->value);
    }
}
