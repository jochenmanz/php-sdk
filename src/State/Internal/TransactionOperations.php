<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\State\Transaction;

/**
 * The sidecar's operations for what a transaction collected.
 *
 * @internal
 */
final class TransactionOperations
{
    /**
     * @param array<string, int|string|null> $etags indexed by bare property name, while the store holds the prefixed key
     *
     * @return list<UpsertTransactionRequest|DeleteTransactionRequest>
     */
    public static function from(
        Transaction $transaction,
        string $prefix,
        array $etags,
        ?Consistency $consistency,
    ): array {
        /** @var list<array{operation: 'upsert', request: array{key: string, value: mixed}}|array{operation: 'delete', request: array{key: string}}> $collected */
        $collected = $transaction->getTransaction();
        $operations = [];
        foreach ($collected as $operation) {
            $key = $operation['request']['key'];
            $etag = (string) ($etags[$key] ?? '');
            $request = $operation['request'];
            if ($operation['operation'] !== 'upsert') {
                $operations[] = new DeleteTransactionRequest($prefix . $key, $etag, consistency: $consistency);
                continue;
            }
            // Transaction::upsert() always stores the value, null included: a missing one is a bug, not a null upsert
            if (!array_key_exists('value', $request)) {
                throw new \LogicException("The upsert of state key '{$key}' carries no value");
            }
            $operations[] = new UpsertTransactionRequest(
                $prefix . $key,
                $request['value'],
                $etag,
                consistency: $consistency,
            );
        }

        return $operations;
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     */
    public static function carriesEtag(array $operations): bool
    {
        return array_any(
            $operations,
            static fn(DeleteTransactionRequest|UpsertTransactionRequest $operation): bool => $operation->etag !== '',
        );
    }
}
