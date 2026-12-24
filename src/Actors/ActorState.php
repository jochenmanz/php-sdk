<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Cache\CacheInterface;
use Dapr\Actors\Internal\ActorStatePhase;
use Dapr\Actors\Internal\CommitFlush;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\KeyNotFound;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Transaction;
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
    private CacheInterface $cache;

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
    public function init(ActorReference $reference, CacheInterface $cache): void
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
            't' => $reference->getActorType(),
            'i' => $reference->getActorId(),
        ]);

        $this->cache = $cache;
    }

    public function saveState(): void
    {
        self::saveBatch([$this]);
    }

    /**
     * Writes require `Ready`. Reads are also allowed during `Committing` because pending operations and the cache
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
     * Commits pending operations across all state objects of a single actor in one transaction.
     *
     * Operations remain pending until acknowledged by the sidecar, so a failed commit can be retried. Duplicate keys
     * across state objects are rejected upfront because operation order between state objects is undefined.
     *
     * @param array<ActorState> $states
     *
     * @return bool false when a cache could not be flushed after the commit and was cleared instead
     *
     * @throws InvalidArgumentException when states belong to different actors or share a pending key
     * @throws \Dapr\Exceptions\DaprException when the sidecar rejects or fails to acknowledge the transaction
     */
    public static function saveBatch(array $states): bool
    {
        $first = reset($states);
        if ($first === false) {
            return true;
        }

        foreach ($states as $state) {
            $state->assertPhase('save', ActorStatePhase::Ready);
            if (
                $state->reference->getActorType() !== $first->reference->getActorType()
                || $state->reference->getActorId() !== $first->reference->getActorId()
            ) {
                throw new InvalidArgumentException('Actor states must belong to the same actor');
            }
        }

        // Guard against sibling tasks mutating state while building, logging, or awaiting the commit.
        self::setPhase($states, ActorStatePhase::Committing);
        try {
            foreach ($states as $state) {
                $state->transaction = $state->stage($state->transaction);
            }
            $transaction = Transaction::merge(...array_map(
                static fn(self $state): Transaction => $state->transaction,
                array_values($states),
            ));
            $first->logger->debug('Committing transaction for {t}||{i}', [
                't' => $first->reference->getActorType(),
                'i' => $first->reference->getActorId(),
            ]);
            $first->actorHandler->saveState($first->reference, $transaction);

            return self::acknowledge($states);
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

    /**
     * Marks operations committed now that the sidecar has accepted them; they must not be resent even if cache
     * flushing fails.
     *
     * @param array<ActorState> $states
     *
     * @return bool whether every cache was flushed
     */
    private static function acknowledge(array $states): bool
    {
        // Clear pending transactions on every state before any cache flush (which may suspend), so an exception
        // during flush cannot leave later states holding already-applied operations.
        foreach ($states as $state) {
            $state->transaction = new Transaction();
            $state->acknowledged();
        }
        $isClean = true;
        foreach ($states as $state) {
            $isClean = CommitFlush::run($state->cache, $state->logger) && $isClean;
        }

        return $isClean;
    }

    /** EXPERIMENT: what {@see Internal\PlainStates} has to save */
    protected function stage(Transaction $pending): Transaction
    {
        return $pending;
    }

    /** EXPERIMENT: the sidecar has confirmed the save */
    protected function acknowledged(): void {}

    public function rollBack(): void
    {
        $this->assertPhase('rollBack', ActorStatePhase::Ready);
        $this->cache->reset();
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
        // read of the same property would bypass the hook. Force blocking waits for cache access and hydration.
        return Scheduler::get()->withoutSuspending(fn(): mixed => Hydrator::resolveFromProperty(
            $this->reflection->getProperty($key),
            $this->currentValue($key),
        ));
    }

    /**
     * Returns the value visible to this turn. Pending deletes read as absent without fetching or caching the store's
     * pre-commit value, so the post-commit flush cannot resurrect it.
     */
    private function currentValue(string $key): mixed
    {
        if ($this->transaction->hasPendingDelete($key)) {
            return self::absentValue($this->reflection->getProperty($key));
        }

        try {
            return $this->cache->getKey($key);
        } catch (KeyNotFound) {
            return $this->loadKey($key);
        }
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
        Scheduler::get()->withoutSuspending(fn() => $this->cache->setKey($key, $value));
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

        $this->cache->setKey($key, $state);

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
        Scheduler::get()->withoutSuspending(fn() => $this->cache->evict($key));
    }
}
