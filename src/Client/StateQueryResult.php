<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Internal\Hydrator;

/**
 * One value that a state query found. `$error` is set instead of `$value` when the store could not load it.
 */
final readonly class StateQueryResult
{
    /**
     * @param mixed $value the value decoded from JSON
     */
    public function __construct(
        public string $key,
        public mixed $value = null,
        public ?string $etag = null,
        public ?string $error = null,
    ) {}

    /**
     * Hydrates the value into a class or a raw type such as `int`, like the `$as` parameter of client read methods.
     */
    public function valueAs(string $type): mixed
    {
        return Hydrator::hydrate($type, $this->value);
    }
}
