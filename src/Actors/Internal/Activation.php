<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\ObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Exceptions\TaskCancelled;
use Psr\Log\LogLevel;
use Throwable;

/**
 * Creates an actor with its states and runs `onActivation()`.
 *
 * @internal
 */
final readonly class Activation
{
    // @mago-expect lint:excessive-parameter-list — collaborators of the runtime
    public function __construct(
        private KeyLedger $ledger,
        private RegisteredClasses $classes,
        private ActorStateManager $stateManager,
        private ObjectFactory $factory,
        private RuntimeLog $log,
        private ?ActorHandler $actorHandler,
    ) {}

    /**
     * @param class-string<Actor> $class
     *
     * @return TurnTicket the first turn
     *
     * @throws NotFound on any failure, `ActorBusy` thrown from a hook included; the cause is attached
     * @throws TaskCancelled
     */
    public function run(string $class, ActivationTicket $ticket): TurnTicket
    {
        $actor = null;
        $owner = null;
        try {
            $states = $this->stateManager->resolveStates($class, $ticket->reference);
            $actor = $this->makeActor($class, $ticket->reference, $states);
            $owner = $this->ledger->bindInstance($ticket, $actor);
            if ($owner !== null) {
                throw new NotFound(sprintf(
                    "Actor instance '%s' for '%s/%s' is already held by live activation %s",
                    $actor::class,
                    $ticket->reference->actorType,
                    $ticket->reference->id,
                    $owner,
                ));
            }

            $this->classes->bind($actor, $class);
            ActorBinding::bind($actor, $this->actorHandler, $ticket->reference);
            $actor->onActivation();

            return $this->ledger->succeedActivation($ticket, $actor, $states);
        } catch (Throwable $exception) {
            // The logger may suspend, so nothing is logged before the key is vacant.
            $this->ledger->unwind($ticket);
            // @mago-expect analysis:impossible-condition,redundant-comparison,redundant-logical-operation — the analyzer misses that `$owner` is set when the `try` block throws
            if ($actor !== null && $owner !== null) {
                $this->log->log(
                    LogLevel::CRITICAL,
                    'Actor instance {class} for {type}/{id} is already held by live activation {owner}',
                    ['class' => $actor::class, ...self::identify($ticket->reference), 'owner' => $owner],
                );
            }

            throw $exception instanceof NotFound || $exception instanceof TaskCancelled
                ? $exception
                : $this->log->notLocated($exception);
        } finally {
            $this->ledger->unwind($ticket);
        }
    }

    /**
     * @return array{type: string, id: string}
     */
    private static function identify(ActorReference $reference): array
    {
        return ['type' => $reference->actorType, 'id' => $reference->id];
    }

    /**
     * @param class-string<Actor> $class
     * @param array<string, ActorState> $states
     *
     * @throws NotFound when the factory returns an instance of another class
     */
    private function makeActor(string $class, ActorReference $reference, array $states): Actor
    {
        $actor = $this->factory->make($class, [...$states, 'id' => $reference->id]);

        return $actor instanceof $class
            ? $actor
            : throw new NotFound("Actor factory did not return an instance of '{$class}'");
    }
}
