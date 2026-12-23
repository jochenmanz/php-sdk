<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DeleteStateFailure;
use Dapr\Exceptions\EtagConflict;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\State\Internal\StateObjects;

class StateManager
{
    private readonly StateObjects $objects;

    public function __construct(
        private StateHandler $state,
    ) {
        $this->objects = new StateObjects($state);
    }

    public function save(string $storeName, StateItem $item): void
    {
        if ($item->etag === null) {
            $this->state->save($storeName, $item);
            return;
        }
        try {
            $this->state->save($storeName, $item);
        } catch (EtagConflict $e) {
            throw new SaveStateFailure(
                "State '{$item->key}' in store '{$storeName}' changed since it was read (ETag mismatch)",
                previous: $e,
            );
        } catch (DaprException $e) {
            throw new SaveStateFailure("Failed to save state '{$item->key}' in store '{$storeName}'", previous: $e);
        }
    }

    /**
     * Reads a key, with a default for one that is missing.
     *
     * @template T of object
     * @template D = null
     *
     * @param D $defaultValue
     * @param array<string, string|int|float|bool> $metadata
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the value, as in {@see StateHandler::get()}
     *
     * @return StateItem<($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|D : ($as is 'string' ? string|D : ($as is 'int' ? int|D : ($as is 'float' ? float|D : ($as is 'bool' ? bool|D : T|D))))))>
     *
     * @throws \InvalidArgumentException when the value does not fit `$as`
     */
    // @mago-expect lint:excessive-parameter-list — all arguments after the key are optional and named
    public function get(
        string $storeName,
        string $key,
        mixed $defaultValue = null,
        array $metadata = [],
        ?Consistency $consistency = null,
        string $as = 'mixed',
    ): StateItem {
        $item = $this->state->get($storeName, $key, $as, consistency: $consistency, metadata: $metadata);
        return new StateItem($key, $item->value ?? $defaultValue, $consistency, $item->etag ?? '', $metadata);
    }

    /**
     * @param list<string> $keys
     * @param array<string, string|int|float|bool> $metadata
     */
    public function deleteKeys(string $storeName, array $keys, array $metadata = []): void
    {
        foreach ($keys as $key) {
            try {
                $this->state->delete($storeName, new DeleteTransactionRequest($key, metadata: $metadata));
            } catch (DaprException $e) {
                throw new DeleteStateFailure("Failed to delete state '{$key}' in store '{$storeName}'", previous: $e);
            }
        }
    }

    /**
     * @param array<string, string|int|float|bool>|null $metadata
     *
     * @throws \Dapr\Exceptions\IllegalStateTransition if `$item` is an open `TransactionalState` (use `commit()`)
     */
    public function saveObject(
        object $item,
        string $prefix = '',
        ?array $metadata = null,
        ?Consistency $consistency = null,
    ): void {
        TransactionalState::assertOutsideTransaction($item, 'saveObject');
        $this->objects->save($item, $prefix, $metadata, $consistency);
    }

    /**
     * @param array<string, string|int|float|bool> $metadata
     *
     * @throws \Dapr\Exceptions\IllegalStateTransition if `$into` is an open `TransactionalState`
     */
    public function loadObject(object $into, string $prefix = '', int $parallelism = 10, array $metadata = []): void
    {
        TransactionalState::assertOutsideTransaction($into, 'loadObject');
        $this->objects->apply($into, $this->objects->read($into, $prefix, $parallelism, $metadata));
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<string, string|int|float|bool> $metadata
     */
    public function executeTransaction(string $storeName, array $operations, array $metadata = []): void
    {
        $this->state->transaction($storeName, $operations, $metadata);
    }

    /** @return array<string, int|string|null> */
    public function getEtagsForObject(object $obj): array
    {
        return $this->objects->etagsOf($obj);
    }

    /**
     * @internal {@see TransactionalState} loads and commits its keys here, in steps of its own
     */
    public function objects(): StateObjects
    {
        return $this->objects;
    }
}
