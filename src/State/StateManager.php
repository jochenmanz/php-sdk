<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Consistency\Consistency;
use Dapr\State\Internal\StateObjects;

/**
 * Reads and writes objects whose public properties are keys. For single keys, use the {@see StateHandler} of the client.
 */
final readonly class StateManager
{
    private StateObjects $objects;

    public function __construct(StateHandler $state)
    {
        $this->objects = new StateObjects($state);
    }

    /**
     * @param array<string, string|int|float|bool>|null $metadata
     *
     * @throws \Dapr\Exceptions\EtagConflict when another process has saved the object since it was loaded
     * @throws \Dapr\Exceptions\IllegalStateTransition if the object was saved since it was loaded, or is an open
     *                                                  `TransactionalState` (use `commit()`)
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
     * @internal {@see TransactionalState} loads and commits its keys here, in steps of its own
     */
    public function objects(): StateObjects
    {
        return $this->objects;
    }
}
