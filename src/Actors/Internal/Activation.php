<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\ObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\NotFound;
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
        private Settlement $settlement,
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
        $states = [];
        $actor = null;
        $owner = null;
        try {
            $states = $this->resolveStates($class, $ticket);
            $actor = $this->makeActor($class, $ticket->reference, $states);
            $owner = $this->ledger->bindInstance($ticket, $actor);
            if ($owner !== null) {
                throw new NotFound(sprintf(
                    "Actor instance '%s' for '%s/%s' is already held by live activation %s",
                    $actor::class,
                    $ticket->reference->getActorType(),
                    $ticket->reference->getActorId(),
                    $owner,
                ));
            }

            $this->classes->bind($actor, $class);
            TraitHelpers::init($actor, $this->actorHandler, $ticket->reference);
            if (($states['plainStates'] ?? null) instanceof PlainStates && method_exists($actor, 'bindPlainStates')) {
                $actor->bindPlainStates($states['plainStates']);
            }
            $actor->onActivation();

            return $this->ledger->succeedActivation($ticket, $actor, $states);
        } catch (Throwable $exception) {
            // The logger may suspend, so nothing is logged before the key is vacant.
            $clearError = $this->abort($ticket, $states);
            // @mago-expect analysis:impossible-condition,redundant-comparison,redundant-logical-operation — the analyzer misses that `$owner` is set when the `try` block throws
            if ($actor !== null && $owner !== null) {
                $this->log->log(
                    LogLevel::CRITICAL,
                    'Actor instance {class} for {type}/{id} is already held by live activation {owner}',
                    ['class' => $actor::class, ...self::identify($ticket->reference), 'owner' => $owner],
                );
            }

            throw $this->failureOf($ticket->reference, $exception, $clearError);
        } finally {
            $this->ledger->unwind($ticket);
        }
    }

    private function failureOf(
        ActorReference $reference,
        Throwable $exception,
        ?Throwable $clearError,
    ): NotFound|TaskCancelled {
        $failure =
            $exception instanceof NotFound || $exception instanceof TaskCancelled
                ? $exception
                : $this->log->notLocated($exception);
        if ($clearError !== null) {
            $this->log->log(
                LogLevel::ERROR,
                'Failed to clear the cache of actor {type}/{id} after its activation failed: {message}',
                [...self::identify($reference), 'message' => $clearError->getMessage()],
            );
        }

        return $failure;
    }

    /**
     * @return array{type: string, id: string}
     */
    private static function identify(ActorReference $reference): array
    {
        return ['type' => $reference->getActorType(), 'id' => $reference->getActorId()];
    }

    /**
     * @param class-string<Actor> $class
     *
     * @return array<string, ActorState>
     */
    private function resolveStates(string $class, ActivationTicket $ticket): array
    {
        if ($ticket->clearFirst) {
            $this->stateManager->clearCache($ticket->reference);
            $this->ledger->markPreActivationCleared($ticket);
        }

        $this->ledger->markStatesResolved($ticket);

        return $this->stateManager->resolveStates($class, $ticket->reference);
    }

    /**
     * @param class-string<Actor> $class
     * @param array<string, ActorState> $states
     *
     * @throws NotFound when the factory returns an instance of another class
     */
    private function makeActor(string $class, ActorReference $reference, array $states): Actor
    {
        $actor = $this->factory->make($class, [...$states, 'id' => $reference->getActorId()]);

        return $actor instanceof $class
            ? $actor
            : throw new NotFound("Actor factory did not return an instance of '{$class}'");
    }

    /**
     * @param array<string, ActorState> $states
     *
     * @return ?Throwable the failure of clearing the cache
     */
    private function abort(ActivationTicket $ticket, array $states): ?Throwable
    {
        $clearTicket = $this->ledger->failActivation($ticket, $states);

        return $clearTicket !== null ? $this->settlement->clear($clearTicket) : null;
    }
}
