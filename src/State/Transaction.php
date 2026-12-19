<?php

declare(strict_types=1);

namespace Dapr\State;

use InvalidArgumentException;

class Transaction
{
    /**
     * @var array<string, array{
     *     order: int,
     *     operation: non-empty-string,
     *     request: array{key: string, value?: mixed}
     * }>
     */
    private array $transaction = [];
    private int $counter = 0;

    /**
     * Combines transactions into one that keeps their operations in order.
     *
     * @throws InvalidArgumentException when a key is touched by more than one transaction
     */
    public static function merge(self ...$transactions): self
    {
        $merged = new self();
        $keys = [];
        foreach ($transactions as $transaction) {
            foreach ($transaction->getTransaction() as $operation) {
                $key = $operation['request']['key'];
                if (array_key_exists($key, $keys)) {
                    throw new InvalidArgumentException("State key '{$key}' is pending in more than one transaction");
                }
                $keys[$key] = true;

                if ($operation['operation'] === 'delete') {
                    $merged->delete($key);
                    continue;
                }

                // upsert() always stores the value, null included: a missing one is a bug, not a null upsert
                if (!array_key_exists('value', $operation['request'])) {
                    throw new \LogicException("The upsert of state key '{$key}' carries no value");
                }
                $merged->upsert($key, $operation['request']['value']);
            }
        }

        return $merged;
    }

    /**
     * @return list<array{
     *     operation: non-empty-string,
     *     request: array{key: string, value?: mixed}
     * }>
     */
    public function getTransaction(): array
    {
        $transaction = array_values($this->transaction);
        usort($transaction, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(static function (array $a): array {
            unset($a['order']);

            return $a;
        }, $transaction);
    }

    public function isEmpty(): bool
    {
        return $this->transaction === [];
    }

    /**
     * Whether the last pending operation on the key deletes it. A later upsert of the same key replaces the delete.
     */
    public function hasPendingDelete(string $key): bool
    {
        return ($this->transaction[$key]['operation'] ?? null) === 'delete';
    }

    public function upsert(string $key, mixed $value): void
    {
        $this->transaction[$key] = [
            'order' => $this->counter++,
            'operation' => 'upsert',
            'request' => [
                'key' => $key,
                'value' => $value,
            ],
        ];
    }

    public function delete(string $key): void
    {
        $this->transaction[$key] = [
            'order' => $this->counter++,
            'operation' => 'delete',
            'request' => [
                'key' => $key,
            ],
        ];
    }
}
