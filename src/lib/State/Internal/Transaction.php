<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use Dapr\Deserialization\IDeserializer;
use Dapr\Serialization\ISerializer;

/**
 * Class Transaction
 * @package Dapr\State\Internal
 */
class Transaction
{
    /**
     * @var bool Whether the transaction is closed
     */
    public bool $is_closed = false;
    /**
     * @var array[] The current transactions
     */
    private array $transaction = [];
    /**
     * @var int Consistent counter for determining order of the transaction
     */
    private int $counter = 0;

    public function __construct(
        private readonly ISerializer $serializer,
        private readonly IDeserializer $deserializer,
    ) {}

    /**
     * Get the ordered transaction to commit
     *
     * @return array[]
     */
    public function getTransaction(): array
    {
        $transaction = array_values($this->transaction);
        usort($transaction, fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(function (array $a): array {
            unset($a['order']);
            if (isset($a['request']['value'])) {
                $a['request']['value'] = $this->serializer->asArray($a['request']['value']);
            }

            return $a;
        }, $transaction);
    }

    public function isEmpty(): bool
    {
        return $this->transaction === [];
    }

    /**
     * Upsert a value in a transaction
     *
     * @param string $key
     * @param mixed $value
     */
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

    /**
     * Delete a value in a transaction
     *
     * @param string $key
     */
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
