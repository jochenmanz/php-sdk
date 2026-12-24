<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Cache\CacheInterface;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\KeyNotFound;
use Dapr\State\Internal\DeclaredProperties;
use Dapr\State\Transaction;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionProperty;

/**
 * EXPERIMENT, see EXPERIMENT.md. The plain state objects of one activation. It is an `ActorState` only so that the runtime
 * commits and rolls it back like today's states, also in one transaction with them.
 *
 * @internal
 */
final class PlainStates extends ActorState
{
    /** @var array<class-string, TrackedState> */
    private array $states = [];
    /** @var list<TrackedState> the states in the save in flight; one that is loaded meanwhile is not among them */
    private array $staged = [];
    private ActorReference $actor;

    public function __construct(
        private readonly ActorHandler $actors,
        private readonly LoggerInterface $log,
    ) {
        parent::__construct($actors, $log);
    }

    #[\Override]
    public function init(ActorReference $reference, CacheInterface $cache): void
    {
        parent::init($reference, $cache);
        $this->actor = $reference;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T the same object for the whole life of the activation
     */
    public function get(string $class): object
    {
        if (!isset($this->states[$class])) {
            $reflection = new ReflectionClass($class);
            $object = $reflection->newInstance();
            $properties = TrackedState::properties($reflection);
            $written = DeclaredProperties::written($object, $reflection);
            foreach ($properties as $property) {
                if ($property->isReadOnly()) {
                    throw new InvalidArgumentException("{$class}::\${$property->getName()} is readonly, so it cannot be state");
                }
                if (!$property->isPromoted() && in_array($property->getName(), $written, true)) {
                    throw new IllegalStateTransition(
                        "The default of {$class}::\${$property->getName()} belongs on the property, not in the constructor",
                    );
                }
            }
            $loaded = new TrackedState($object, $this->load(array_map(
                static fn(ReflectionProperty $property): string => $property->getName(),
                $properties,
            )));
            // Another task may have loaded it in the meantime, and may already have changed its object.
            $this->states[$class] ??= $loaded;
        }

        return $this->states[$class]->object;
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, mixed>
     */
    private function load(array $names): array
    {
        $reads = Concurrent::all(...array_map(fn(string $name): \Closure => function () use ($name): array {
            try {
                return [$name => $this->actors->getState($this->actor, $name)];
            } catch (KeyNotFound) {
                return [];
            }
        }, $names));

        return array_merge(...$reads);
    }

    #[\Override]
    protected function stage(Transaction $pending): Transaction
    {
        $this->staged = array_values($this->states);

        return Transaction::merge(...array_map(
            static fn(TrackedState $state): Transaction => $state->stage(),
            $this->staged,
        ));
    }

    #[\Override]
    protected function acknowledged(): void
    {
        foreach ($this->staged as $state) {
            $state->acknowledge();
        }
    }

    #[\Override]
    public function rollBack(): void
    {
        parent::rollBack();
        foreach ($this->states as $state) {
            $state->rollBack();
        }
    }

    /** Follows a rollback after which the actor goes on. Reads from Dapr only after a failed save. */
    public function refresh(): void
    {
        foreach ($this->states as $state) {
            $state->refresh($this->load(...));
        }
    }

    /** After the last save of a turn: a write that came too late is reported and undone, so memory equals the store. */
    public function reportLateWrites(): void
    {
        foreach ($this->states as $class => $state) {
            $late = $state->unsaved();
            if ($late === []) {
                continue;
            }
            $state->rollBack();
            $this->log->error('{class} of actor {t}||{i} was changed while it was saved. Not saved: {properties}', [
                'class' => $class,
                't' => $this->actor->getActorType(),
                'i' => $this->actor->getActorId(),
                'properties' => implode(', ', $late),
            ]);
        }
    }
}
