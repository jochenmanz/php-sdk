<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Cache\CacheInterface;
use Dapr\Actors\Internal\ActorStatePhase;
use Dapr\Actors\Internal\CommitFlush;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\KeyNotFound;
use Dapr\Helpers\Hydrator;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Transaction;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionProperty;

// @mago-expect lint:cyclomatic-complexity — the magic accessors, the lifecycle guards and the commit sequence belong together
// @mago-expect lint:too-many-methods — one guard per entry point plus the property interception
// @mago-expect lint:kan-defect — the phase guard, the property hooks and the commit sequence share one lifecycle
abstract class ActorState
{
    private ActorStatePhase $phase = ActorStatePhase::Uninitialized;
    private Transaction $transaction;
    private ReflectionClass $reflection;
    private ActorReference $reference;
    private CacheInterface $cache;
    private bool $lastCommitCacheClean = true;

    public function __construct(
        private ActorHandler $actorHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * Whether the most recent committed batch flushed this state's cache without error.
     *
     * @internal
     */
    public function isLastCommitCacheClean(): bool
    {
        return $this->lastCommitCacheClean;
    }

    /**
     * Binds the state to its actor and cache. The actor runtime calls it before the actor's turn.
     *
     * @internal called by {@see ActorStateManager}; application code never initializes a state itself
     *
     * @throws IllegalStateTransition When the state is already initialized, or a property was assigned before: such a
     *                                write is plain memory and would be discarded here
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
        foreach ($this->reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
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
     * Writes need a ready state. Reads are allowed while a commit is in flight too: the pending operations and the
     * cache stay as they are until it has been acknowledged.
     *
     * @throws IllegalStateTransition Before init(), and for a write while a commit is in flight
     */
    private function assertPhase(string $trigger, ActorStatePhase ...$allowed): void
    {
        if (!in_array($this->phase, $allowed, true)) {
            throw IllegalStateTransition::of($this, $this->phase, $trigger);
        }
    }

    /**
     * Commits the pending operations of every state of one actor in a single actor-state transaction.
     *
     * Nothing is acknowledged, flushed or reset unless the sidecar accepts the transaction, so a failed commit can be
     * retried with the same pending operations. A key that is pending in two states is rejected before any request,
     * even when both values match, because the transaction has no defined order between states.
     *
     * @param array<ActorState> $states
     *
     * @throws InvalidArgumentException when the states belong to different actors or queue the same key
     * @throws \Dapr\Exceptions\DaprException when the sidecar refuses the transaction or does not acknowledge it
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
                $state->reference->getActorType() !== $first->reference->getActorType()
                || $state->reference->getActorId() !== $first->reference->getActorId()
            ) {
                throw new InvalidArgumentException('Actor states must belong to the same actor');
            }
        }

        // The commit waits on the sidecar, and building and logging it may run caller code that suspends, so a
        // sibling task can run meanwhile: refuse what would race it from the first step on
        self::setPhase($states, ActorStatePhase::Committing);
        try {
            $transaction = Transaction::merge(...array_map(
                static fn(self $state): Transaction => $state->transaction,
                array_values($states),
            ));
            $first->logger->debug('Committing transaction for {t}||{i}', [
                't' => $first->reference->getActorType(),
                'i' => $first->reference->getActorId(),
            ]);
            $first->actorHandler->saveActorState($first->reference, $transaction);
            self::acknowledge($states);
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
     * The sidecar holds the operations now, so they are never sent again, even when a cache cannot be written.
     *
     * @param array<ActorState> $states
     */
    private static function acknowledge(array $states): void
    {
        // Every state forgets its operations before any cache flush, which may suspend: an error thrown into a flush
        // must not leave a later state holding operations the sidecar already applied.
        foreach ($states as $state) {
            $state->transaction = new Transaction();
        }
        foreach ($states as $state) {
            $state->lastCommitCacheClean = CommitFlush::run($state->cache, $state->logger);
        }
    }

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
        if (!$this->reflection->hasProperty($key)) {
            return null;
        }

        // A property hook never suspends: PHP keeps its recursion guard up while the fiber is suspended, so a sibling's
        // read of the same property would bypass the hook. Every wait in here, the cache's or a value's own
        // hydration included, blocks instead.
        return Scheduler::get()->withoutSuspending(fn(): mixed => Hydrator::resolveFromProperty(
            $this->reflection->getProperty($key),
            $this->currentValue($key),
        ));
    }

    /**
     * The value this turn sees. A pending delete reads like a key the sidecar does not hold. The sidecar keeps the old
     * value until the commit, so it is neither fetched nor cached, and the flush after the commit cannot restore it.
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

    /** What a key the sidecar does not hold reads as: the declared default, or null without one. */
    private static function absentValue(ReflectionProperty $property): mixed
    {
        return $property->hasDefaultValue() ? $property->getDefaultValue() : null;
    }

    public function __set(string $key, mixed $value): void
    {
        $this->assertPhase('write', ActorStatePhase::Ready);
        if (!$this->reflection->hasProperty($key)) {
            throw new InvalidArgumentException(
                "{$key} on " . static::class . ' is not defined and thus will not be stored.',
            );
        }
        // A property hook never suspends; see __get()
        Scheduler::get()->withoutSuspending(fn() => $this->cache->setKey($key, $value));
        $this->transaction->upsert($key, $value);
    }

    private function loadKey(string $key): mixed
    {
        $property = $this->reflection->getProperty($key);

        try {
            // Waits for the answer instead of suspending the task: while this property hook runs, PHP's recursion guard
            // makes a sibling's read of the same property bypass the hook, and a sibling could assign or delete the
            // key before the fetched value is cached
            // @mago-expect analysis:mixed-assignment — actor state values are intentionally untyped payloads
            $state = $this->actorHandler->getActorStateBlocking($this->reference, $key);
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
        if (!$this->reflection->hasProperty($key)) {
            return false;
        }

        // A property hook never suspends; see __get()
        return Scheduler::get()->withoutSuspending(fn(): bool => $this->currentValue($key) !== null);
    }

    public function __unset(string $key): void
    {
        $this->assertPhase('unset', ActorStatePhase::Ready);
        if (!$this->reflection->hasProperty($key)) {
            throw new InvalidArgumentException(
                "{$key} on " . static::class . ' is not defined and thus cannot be deleted.',
            );
        }
        $this->transaction->delete($key);
        // A property hook never suspends; see __get()
        Scheduler::get()->withoutSuspending(fn() => $this->cache->evict($key));
    }
}
