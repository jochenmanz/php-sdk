<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * A condition on the values of a state store. Fields are paths into the value, such as `person.org`:
 *
 *     StateQueryFilter::allOf(
 *         StateQueryFilter::equals('status', 'active'),
 *         StateQueryFilter::in('state', ['CA', 'WA']),
 *     )
 */
final readonly class StateQueryFilter implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $condition the operator and its operand, as Dapr reads them
     */
    private function __construct(
        private array $condition,
    ) {}

    public static function equals(string $field, mixed $value): self
    {
        return new self(['EQ' => [$field => $value]]);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public static function in(string $field, array $values): self
    {
        return new self(['IN' => [$field => array_values($values)]]);
    }

    public static function allOf(self ...$filters): self
    {
        return new self(['AND' => array_values($filters)]);
    }

    public static function anyOf(self ...$filters): self
    {
        return new self(['OR' => array_values($filters)]);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->condition;
    }
}
