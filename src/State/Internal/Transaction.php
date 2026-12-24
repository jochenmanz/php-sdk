<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use InvalidArgumentException;

/**
 * Pending writes and deletes of state keys, at most one per key, in the order of the last change of each key.
 *
 * @internal
 */
final class Transaction
{
    /** @var array<string, array{operation: 'upsert'|'delete', request: array{key: string, value?: mixed}}> */
    private array $operations = [];

    /**
     * @throws InvalidArgumentException when a key is touched by more than one transaction
     */
    public static function merge(self ...$transactions): self
    {
        $merged = new self();
        foreach ($transactions as $transaction) {
            foreach ($transaction->operations as $key => $operation) {
                if (array_key_exists($key, $merged->operations)) {
                    throw new InvalidArgumentException("State key '{$key}' is pending in more than one transaction");
                }
                $merged->operations[$key] = $operation;
            }
        }

        return $merged;
    }

    /**
     * @return list<array{operation: 'upsert'|'delete', request: array{key: string, value?: mixed}}> the operations as
     *         the sidecar reads them; an upsert always has a `value`
     */
    public function operations(): array
    {
        return array_values($this->operations);
    }

    public function isEmpty(): bool
    {
        return $this->operations === [];
    }

    public function hasPendingDelete(string $key): bool
    {
        return ($this->operations[$key]['operation'] ?? null) === 'delete';
    }

    public function upsert(string $key, mixed $value): void
    {
        $this->record($key, ['operation' => 'upsert', 'request' => ['key' => $key, 'value' => $value]]);
    }

    public function delete(string $key): void
    {
        $this->record($key, ['operation' => 'delete', 'request' => ['key' => $key]]);
    }

    /**
     * @param array{operation: 'upsert'|'delete', request: array{key: string, value?: mixed}} $operation
     */
    private function record(string $key, array $operation): void
    {
        // A replaced operation moves to the end
        unset($this->operations[$key]);
        $this->operations[$key] = $operation;
    }
}
