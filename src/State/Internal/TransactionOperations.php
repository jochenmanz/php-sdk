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
            $operations[] = $operation['operation'] === 'upsert'
                ? new UpsertTransactionRequest(
                    $prefix . $key,
                    $operation['request']['value'] ?? null,
                    $etag,
                    consistency: $consistency,
                )
                : new DeleteTransactionRequest($prefix . $key, $etag, consistency: $consistency);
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
