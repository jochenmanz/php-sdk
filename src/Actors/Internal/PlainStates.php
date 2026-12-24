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
            if (DeclaredProperties::written($object, $reflection) !== []) {
                throw new IllegalStateTransition("Defaults of {$class} belong on its properties, not in the constructor");
            }
            $loaded = new TrackedState($object, $this->load($reflection));
            // Another task may have loaded it in the meantime, and may already have changed its object.
            $this->states[$class] ??= $loaded;
        }

        return $this->states[$class]->object;
    }

    /** @return array<string, mixed> */
    private function load(ReflectionClass $reflection): array
    {
        $names = array_map(
            static fn(ReflectionProperty $property): string => $property->getName(),
            DeclaredProperties::of($reflection),
        );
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
    protected function stage(): Transaction
    {
        return Transaction::merge(...array_map(
            static fn(TrackedState $state): Transaction => $state->stage(),
            array_values($this->states),
        ));
    }

    #[\Override]
    protected function acknowledged(): void
    {
        foreach ($this->states as $state) {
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
