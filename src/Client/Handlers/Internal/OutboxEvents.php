<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\UpsertTransactionRequest;

/**
 * Puts the events for Dapr's outbox where Dapr handles them correctly: directly before the upsert of the same key.
 *
 * Dapr 1.19 removes the events from the list while it iterates over it, and so skips the operation that follows an event. In
 * any other order it may crash, or store an event and publish the full value in its place.
 *
 * @phpstan-type Operation DeleteTransactionRequest|UpsertTransactionRequest
 *
 * @internal
 */
final class OutboxEvents
{
    /** What Dapr reads as true */
    private const array TRUTHY = ['1', 'true', 't', 'yes', 'y', 'on'];

    private function __construct() {}

    /**
     * @param list<Operation> $operations
     *
     * @return list<Operation>
     *
     * @throws \InvalidArgumentException when an event belongs to no upsert, or a key has two events
     */
    public static function arrange(array $operations): array
    {
        $events = [];
        foreach (array_filter($operations, self::isEvent(...)) as $event) {
            if (array_key_exists($event->key, $events)) {
                throw new \InvalidArgumentException(
                    "The transaction has more than one outbox event for the key '{$event->key}'.",
                );
            }
            $events[$event->key] = $event;
        }
        $arranged = [];
        foreach ($operations as $operation) {
            if (self::isEvent($operation)) {
                continue;
            }
            if ($operation instanceof UpsertTransactionRequest && array_key_exists($operation->key, $events)) {
                $arranged[] = $events[$operation->key];
                unset($events[$operation->key]);
            }
            $arranged[] = $operation;
        }
        if ($events !== []) {
            $key = array_key_first($events);
            throw new \InvalidArgumentException(
                "Dapr publishes the outbox event for the key '{$key}' only together with an upsert of that key.",
            );
        }

        return $arranged;
    }

    private static function isEvent(DeleteTransactionRequest|UpsertTransactionRequest $operation): bool
    {
        return $operation instanceof UpsertTransactionRequest
        && in_array(strtolower(trim((string) ($operation->metadata['outbox.projection'] ?? ''))), self::TRUTHY, true);
    }
}
