<?php

declare(strict_types=1);

namespace Dapr\Mocks;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Mocks\ActorSchedule\ActorWorld;
use Dapr\Mocks\ActorSchedule\BrokenGuardMode;
use Dapr\Mocks\ActorSchedule\BrokenGuardRuntime;
use Dapr\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Mocks\ActorSchedule\SeamActor;
use Dapr\Mocks\ActorSchedule\SeamActorState;
use Dapr\Mocks\ActorSchedule\SeamCache;
use Dapr\Mocks\ActorSchedule\SeamLogger;
use Dapr\Mocks\ActorSchedule\SeamObjectFactory;
use Dapr\Mocks\ActorSchedule\Seams;
use Dapr\Mocks\ActorSchedule\SeamSidecarTransport;
use Dapr\Mocks\ActorSchedule\TurnOutcome;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * Self-contained deterministic Fiber schedule harness for {@see ActorRuntime}.
 *
 * Wires controlled seam doubles for ObjectFactory, CacheInterface, Actor hooks/getters,
 * sidecar state commit transport, and LoggerInterface around either the real {@see ActorRuntime}
 * or a test-only {@see BrokenGuardRuntime} mutation double, and provides reusable invariant assertions.
 */
final class ActorScheduleHarness
{
    public readonly Seams $seams;

    public readonly ActorWorld $world;

    public readonly SeamObjectFactory $factory;

    public readonly SeamSidecarTransport $transport;

    public readonly SeamLogger $logger;

    public readonly ActorHandler $actorHandler;

    public readonly ActorConfig $config;

    public readonly ActorStateManager $stateManager;

    public readonly ActorRuntime $runtime;

    private int $probeCounter = 0;

    /**
     * @param array<string, class-string<Actor>> $actors
     */
    public function __construct(array $actors = ['SeamActor' => SeamActor::class], ?BrokenGuardMode $brokenGuard = null)
    {
        $this->seams = new Seams();
        $this->world = new ActorWorld();
        $this->transport = new SeamSidecarTransport($this->world, $this->seams);
        $this->actorHandler = new ActorHandler($this->transport);
        $this->logger = new SeamLogger($this->world, $this->seams);
        $this->factory = new SeamObjectFactory($this->world, $this->seams, $this->actorHandler, $this->logger);
        $this->config = new ActorConfig($actors, cacheClass: SeamCache::class);
        $this->stateManager = new ActorStateManager($this->config, $this->factory, $this->logger);

        $this->runtime = $brokenGuard === null
            ? new ActorRuntime($this->config, $this->stateManager, $this->factory, $this->logger, $this->actorHandler)
            : new BrokenGuardRuntime(
                $brokenGuard,
                $this->seams,
                $this->config,
                $this->stateManager,
                $this->factory,
                $this->logger,
                $this->actorHandler,
            );
    }

    public static function create(
        ?BrokenGuardMode $brokenGuard = null,
        array $actors = ['SeamActor' => SeamActor::class],
    ): self {
        return new self($actors, $brokenGuard);
    }

    /**
     * Create a {@see ScheduleSession} wired to notify {@see ActorWorld} when a Fiber unwinds on abandonment.
     */
    public function session(): ScheduleSession
    {
        return ScheduleExplorer::session(fn(string $fiber): null => $this->onFiberUnwound($fiber));
    }

    /**
     * Bind an externally created {@see ScheduleSession} (for {@see ScheduleExplorer::explore()}) to this harness's world.
     */
    public function bindUnwindHandler(): Closure
    {
        return fn(string $fiber): null => $this->onFiberUnwound($fiber);
    }

    /**
     * Run one turn through {@see ActorRuntime::resolveActor()} with full turn/write/refusal accounting.
     *
     * @param Closure(SeamActor): mixed $loan
     */
    public function turn(ActorReference $reference, Closure $loan): mixed
    {
        $key = ActorWorld::keyOf($reference);
        $fiber = ScheduleSession::currentFiberName();
        $beforeEffects = $this->world->snapshotFiberEffects($fiber);
        $turnId = $this->world->beginTurn($key, $fiber);

        $completed = false;
        try {
            $result = $this->runtime->resolveActor($reference, function (Actor $actor) use ($turnId, $loan): mixed {
                if ($actor instanceof SeamActor) {
                    $this->world->bindTurnGeneration($turnId, $actor->generation());
                }

                return $loan($actor);
            });
            $completed = true;
        } catch (ActorBusy $busy) {
            $completed = true;
            $this->world->endTurn($turnId, TurnOutcome::Refused);
            $this->world->verifyRefusalPurityFor($fiber, "turn({$key})", $beforeEffects);

            throw $busy;
        } catch (Throwable $error) {
            $completed = true;
            $this->world->endTurn($turnId, TurnOutcome::Failed);

            throw $error;
        } finally {
            if (!$completed) {
                $this->world->endTurn($turnId, TurnOutcome::Abandoned);
            }
        }

        $this->world->endTurn($turnId, TurnOutcome::Succeeded);

        return $result;
    }

    /**
     * Run a deactivation through {@see ActorRuntime::deactivateActor()} with generation & refusal accounting.
     */
    public function deactivate(Actor $actor, ?string $actorType = null): void
    {
        $fiber = ScheduleSession::currentFiberName();
        $beforeEffects = $this->world->snapshotFiberEffects($fiber);
        $key = null;
        $deactivationId = null;

        if ($actor instanceof SeamActor) {
            $type = $actorType ?? $actor->declaredType();
            $key = ActorWorld::keyFor($type, $actor->rawId());
            $deactivationId = $this->world->beginDeactivation($key, $actor->generation(), $fiber);
        }

        try {
            $this->runtime->deactivateActor($actor, $actorType);
        } catch (ActorBusy $busy) {
            $this->world->verifyRefusalPurityFor($fiber, 'deactivate(' . ($key ?? 'actor') . ')', $beforeEffects);

            throw $busy;
        } finally {
            if ($deactivationId !== null) {
                $this->world->endDeactivation($deactivationId);
            }
        }
    }

    /**
     * Construct a standalone {@see SeamActor} instance not held by the runtime (generation 0).
     */
    public function createUnheldActor(string $id, string $declaredType = 'SeamActor'): SeamActor
    {
        $state = new SeamActorState($this->actorHandler, $this->logger);

        return new SeamActor($id, $state, $this->world, $this->seams, $declaredType, 0);
    }

    public function assertNoLostWrites(): void
    {
        $this->world->assertNoLostWrites();
    }

    public function assertSingleClearing(?ActorReference $reference = null): void
    {
        $this->world->assertSingleClearing($reference !== null ? ActorWorld::keyOf($reference) : null);
    }

    public function assertReplacementIntegrity(?ActorReference $reference = null): void
    {
        $this->world->assertReplacementIntegrity($reference !== null ? ActorWorld::keyOf($reference) : null);
    }

    public function assertRefusalPurity(): void
    {
        $this->world->assertRefusalPurity();
    }

    /**
     * Property P6 (Quiescence): after all Fibers have finished or unwound, verify that `$reference`
     * returns to an idle/vacant state capable of admitting a fresh turn and committing its write to the sidecar.
     */
    public function assertQuiescence(ActorReference $reference): void
    {
        $key = ActorWorld::keyOf($reference);
        $probeValue = '__quiescence_probe_' . ++$this->probeCounter;
        $commitsBefore = count($this->world->commits($key));

        $this->seams->pause();
        try {
            $this->turn($reference, static function (SeamActor $actor) use ($probeValue): void {
                $actor->writeSecondary($probeValue);
            });
        } catch (ActorBusy $busy) {
            Assert::fail(
                "Quiescence invariant failed on '{$key}': fresh probe turn was refused with ActorBusy ({$busy->getMessage()})",
            );
        } catch (Throwable $error) {
            Assert::fail(
                "Quiescence invariant failed on '{$key}': fresh probe turn threw "
                . $error::class
                . ": {$error->getMessage()}",
            );
        } finally {
            $this->seams->unpause();
        }

        $commitsAfter = $this->world->commits($key);
        $newCommits = array_slice($commitsAfter, $commitsBefore);
        $committedProbe = false;
        foreach ($newCommits as $commit) {
            if ($commit['succeeded'] && ($commit['upserts']['secondary'] ?? null) === $probeValue) {
                $committedProbe = true;
                break;
            }
        }

        if (!$committedProbe) {
            Assert::fail(
                "Quiescence invariant failed on '{$key}': fresh probe turn returned without committing probe write '{$probeValue}' to the sidecar (leaked active turn count)",
            );
        }
    }

    private function onFiberUnwound(string $fiber): null
    {
        $this->world->markFiberUnwound($fiber);

        return null;
    }
}
