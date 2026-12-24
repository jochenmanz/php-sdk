<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActorStatePhase;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\Internal\KeyNotFound;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Internal\Transaction;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionProperty;

// @mago-expect lint:cyclomatic-complexity — magic accessors, lifecycle guards, and commit sequence belong together
// @mago-expect lint:too-many-methods — one guard per entry point plus property interception
// @mago-expect lint:kan-defect — phase guard, property hooks, and commit sequence share one lifecycle
abstract class ActorState
{
    private ActorStatePhase $phase = ActorStatePhase::Uninitialized;
    private Transaction $transaction;
    private ReflectionClass $reflection;
    private ActorReference $reference;
    /** @var array<string, mixed> the values that were read or written, by key */
    private array $values = [];

    public function __construct(
        private ActorHandler $actorHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * @internal called by {@see Internal\ActorStateManager}; application code never initializes state directly
     *
     * @throws IllegalStateTransition if already initialized, or if a property was assigned beforehand (such writes
     *                                bypass change tracking and would be discarded)
     */
    public function init(ActorReference $reference): void
    {
        if ($this->phase !== ActorStatePhase::Uninitialized) {
            throw IllegalStateTransition::of($this, $this->phase, 'init');
        }

        $reflection = new ReflectionClass($this);
        $written = DeclaredProperties::written($this, $reflection);
        if ($written !== []) {
            throw new IllegalStateTransition(
                static::class . ' was written before init(), which would be discarded: ' . implode(', ', $written),
            );
        }

        $this->reference = $reference;
        $this->reflection = $reflection;
        foreach (DeclaredProperties::of($reflection) as $property) {
            // @mago-expect analysis:string-member-selector — unset the reflected public property to enable magic access
            unset($this->{$property->name});
        }
        $this->phase = ActorStatePhase::Ready;
        $this->transaction = new Transaction();
        $this->logger->debug('Starting a new transaction for {t}||{i}', [
            't' => $reference->actorType,
            'i' => $reference->id,
        ]);
    }

    public function saveState(): void
    {
        self::saveBatch([$this]);
    }

    /**
     * Writes require `Ready`. Reads are also allowed during `Committing` because pending operations and the values
     * remain intact until the commit is acknowledged.
     *
     * @throws IllegalStateTransition before `init()`, or on writes while a commit is in flight
     */
    private function assertPhase(string $trigger, ActorStatePhase ...$allowed): void
    {
        if (!in_array($this->phase, $allowed, true)) {
            throw IllegalStateTransition::of($this, $this->phase, $trigger);
        }
    }

    /**
     * @internal
     *
     * Commits pending operations across all state objects of a single actor in one transaction.
     *
     * Operations remain pending until acknowledged by the sidecar, so a failed commit can be retried. Duplicate keys
     * across state objects are rejected upfront because operation order between state objects is undefined.
     *
     * @param array<ActorState> $states
     *
     * @throws InvalidArgumentException when states belong to different actors or share a pending key
     * @throws \Dapr\Exceptions\DaprException when the sidecar rejects or fails to acknowledge the transaction
     */
    public static function saveBatch(array $states): void
    {
        $first = reset($states);
        if ($first === false) {
            return;
        }

        foreach ($states as $state) {
            $state->assertPhase('save', ActorStatePhase::Ready);
            if (
                $state->reference->actorType !== $first->reference->actorType
                || $state->reference->id !== $first->reference->id
            ) {
                throw new InvalidArgumentException('Actor states must belong to the same actor');
            }
        }

        // Guard against sibling tasks mutating state while building, logging, or awaiting the commit.
        self::setPhase($states, ActorStatePhase::Committing);
        try {
            $transaction = Transaction::merge(...array_map(
                static fn(self $state): Transaction => $state->transaction,
                array_values($states),
            ));
            $first->logger->debug('Committing transaction for {t}||{i}', [
                't' => $first->reference->actorType,
                'i' => $first->reference->id,
            ]);
            $first->actorHandler->saveState($first->reference, $transaction);
            foreach ($states as $state) {
                $state->transaction = new Transaction();
            }
        } finally {
            self::setPhase($states, ActorStatePhase::Ready);
        }
    }

    /**
     * @param array<ActorState> $states
     */
    private static function setPhase(array $states, ActorStatePhase $phase): void
    {
        foreach ($states as $state) {
            $state->phase = $phase;
        }
    }

    public function rollBack(): void
    {
        $this->assertPhase('rollBack', ActorStatePhase::Ready);
        $this->values = [];
        $this->logger->debug('Rolled back transaction');
        $this->transaction = new Transaction();
    }

    public function __get(string $key): mixed
    {
        $this->assertPhase('read', ActorStatePhase::Ready, ActorStatePhase::Committing);
        if (!DeclaredProperties::includes($this->reflection, $key)) {
            return null;
        }

        // Property hooks must never suspend: PHP keeps the recursion guard active across suspension, so a sibling
        // read of the same property would bypass the hook. Force blocking waits for loading and hydration.
        return Scheduler::get()->withoutSuspending(fn(): mixed => Hydrator::resolveFromProperty(
            $this->reflection->getProperty($key),
            $this->currentValue($key),
        ));
    }

    /**
     * Returns the value visible to this turn. Pending deletes read as absent without fetching the store's
     * pre-commit value.
     */
    private function currentValue(string $key): mixed
    {
        if ($this->transaction->hasPendingDelete($key)) {
            return self::absentValue($this->reflection->getProperty($key));
        }

        return array_key_exists($key, $this->values) ? $this->values[$key] : $this->loadKey($key);
    }

    private static function absentValue(ReflectionProperty $property): mixed
    {
        return $property->hasDefaultValue() ? $property->getDefaultValue() : null;
    }

    public function __set(string $key, mixed $value): void
    {
        $this->assertPhase('write', ActorStatePhase::Ready);
        if (!DeclaredProperties::includes($this->reflection, $key)) {
            throw new InvalidArgumentException(
                "{$key} on " . static::class . ' is not defined and thus will not be stored.',
            );
        }
        $this->values[$key] = $value;
        $this->transaction->upsert($key, $value);
    }

    private function loadKey(string $key): mixed
    {
        $property = $this->reflection->getProperty($key);

        try {
            // Blocks instead of suspending, because the property hooks run this inside withoutSuspending(); see __get().
            // @mago-expect analysis:mixed-assignment — actor state values are intentionally untyped payloads
            $state = $this->actorHandler->getState($this->reference, $key);
        } catch (KeyNotFound) {
            // @mago-expect analysis:mixed-assignment — reflected state defaults may have any declared type
            $state = self::absentValue($property);
        }

        $this->values[$key] = $state;

        return $state;
    }

    public function __isset(string $key): bool
    {
        $this->assertPhase('read', ActorStatePhase::Ready, ActorStatePhase::Committing);
        if (!DeclaredProperties::includes($this->reflection, $key)) {
            return false;
        }

        return Scheduler::get()->withoutSuspending(fn(): bool => $this->currentValue($key) !== null);
    }

    public function __unset(string $key): void
    {
        $this->assertPhase('unset', ActorStatePhase::Ready);
        if (!DeclaredProperties::includes($this->reflection, $key)) {
            throw new InvalidArgumentException(
                "{$key} on " . static::class . ' is not defined and thus cannot be deleted.',
            );
        }
        $this->transaction->delete($key);
        unset($this->values[$key]);
    }
}
