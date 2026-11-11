<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use Dapr\Helpers\JsonHelper;
use InvalidArgumentException;

class Transaction
{
    private bool $is_closed = false;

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

                $merged->upsert($key, $operation['request']['value'] ?? null);
            }
        }

        return $merged;
    }

    public function close(): void
    {
        $this->is_closed = true;
    }

    public function isClosed(): bool
    {
        return $this->is_closed;
    }

    /**
     * @return list<array{
     *     operation: non-empty-string,
     *     request: array{key: string, value?: mixed}
     * }>
     */
    public function getTransaction(): array
    {
        // @infection-ignore-all — array operations verified via HTTP body assertions
        $transaction = array_values($this->transaction);
        usort($transaction, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(static function (array $a): array {
            unset($a['order']);
            if (($a['request']['value'] ?? null) !== null) {
                $a['request']['value'] = JsonHelper::decode(JsonHelper::encode($a['request']['value']));
            }

            return $a;
        }, $transaction);
    }

    public function isEmpty(): bool
    {
        return $this->transaction === [];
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
