<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\Internal\KeyNotFound;
use Dapr\State\Internal\Transaction;
use InvalidArgumentException;

/**
 * The state objects of one activation. They are loaded when the actor asks for them, and saved together.
 *
 * @internal
 */
final class ActorStates
{
    private ActorStatesPhase $phase = ActorStatesPhase::Ready;

    /** @var array<class-string, TrackedState> */
    private array $states = [];

    public function __construct(
        private readonly ActorHandler $actors,
        private readonly ActorReference $actor,
    ) {}

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T the same object for the whole activation
     *
     * @throws InvalidArgumentException when the class cannot hold state, shares a key with another one, or a stored value does
     *                                  not fit its property
     */
    public function get(string $class): object
    {
        if (!array_key_exists($class, $this->states)) {
            $loaded = new TrackedState(StateProperties::newObject($class), $this->load(...));
            $this->assertOwnKeys($class, $loaded);
            // Another task may have loaded it in the meantime, and may already have changed its object.
            // @mago-expect analysis:redundant-null-coalesce — the analyzer does not see the other task
            $this->states[$class] ??= $loaded;
        }

        /** @var T */
        return $this->states[$class]->object;
    }

    /**
     * Saves the changes of all states in one transaction. A write meanwhile stays a change for the next save.
     *
     * @throws IllegalStateTransition during another save or a rollback
     * @throws \Dapr\Exceptions\DaprException when the sidecar does not confirm the transaction
     */
    public function save(): void
    {
        $this->exclusively(ActorStatesPhase::Saving, 'save', function (): void {
            $states = array_values($this->states); // One that is loaded meanwhile is not part of this save.
            $transaction = Transaction::merge(...array_map(
                static fn(TrackedState $state): Transaction => $state->stage(),
                $states,
            ));
            foreach ($states as $state) {
                $state->sending();
            }
            $this->actors->saveState($this->actor, $transaction);
            foreach ($states as $state) {
                $state->saved();
            }
        });
    }

    /**
     * Gives every object the values that were saved last. Reads from Dapr only what a failed save may have written.
     *
     * @throws IllegalStateTransition during a save or another rollback
     */
    public function rollBack(): void
    {
        $this->exclusively(ActorStatesPhase::RollingBack, 'rollBack', function (): void {
            foreach ($this->states as $state) {
                $state->rollBack();
            }
            foreach ($this->states as $state) {
                $state->refresh();
            }
        });
    }

    /** @return array<class-string, list<string>> names of the properties that differ from what was saved last, by class */
    public function unsaved(): array
    {
        return array_filter(array_map(static fn(TrackedState $state): array => $state->unsaved(), $this->states));
    }

    /**
     * Two objects with the same key would each keep their own value of it, and overwrite each other's changes.
     *
     * @param class-string $class
     */
    private function assertOwnKeys(string $class, TrackedState $loaded): void
    {
        foreach ($this->states as $other => $state) {
            $shared = array_intersect($loaded->keys(), $state->keys());
            if ($other !== $class && $shared !== []) {
                throw new InvalidArgumentException(sprintf(
                    'The state classes %s and %s of one actor both declare: %s',
                    $other,
                    $class,
                    implode(', ', $shared),
                ));
            }
        }
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, mixed> the values of those that exist
     */
    private function load(array $keys): array
    {
        return array_merge(...Concurrent::all(...array_map(fn(string $key): Closure => function () use ($key): array {
            try {
                return [$key => $this->actors->getState($this->actor, $key)];
            } catch (KeyNotFound) {
                return [];
            }
        }, $keys)));
    }

    /** @param Closure(): void $step */
    private function exclusively(ActorStatesPhase $phase, string $trigger, Closure $step): void
    {
        if ($this->phase !== ActorStatesPhase::Ready) {
            throw IllegalStateTransition::of($this, $this->phase, $trigger);
        }

        $this->phase = $phase;
        try {
            $step();
        } finally {
            $this->phase = ActorStatesPhase::Ready;
        }
    }
}
