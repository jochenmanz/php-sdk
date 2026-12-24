<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Tests\Mocks\ActorSchedule\ActorWorld;
use Dapr\Tests\Mocks\ActorSchedule\BrokenGuardRuntime;
use Dapr\Tests\Mocks\ActorSchedule\ScheduleSession;
use Dapr\Tests\Mocks\ActorSchedule\SeamActor;
use Dapr\Tests\Mocks\ActorSchedule\SeamActorState;
use Dapr\Tests\Mocks\ActorSchedule\SeamCache;
use Dapr\Tests\Mocks\ActorSchedule\SeamLogger;
use Dapr\Tests\Mocks\ActorSchedule\SeamObjectFactory;
use Dapr\Tests\Mocks\ActorSchedule\Seams;
use Dapr\Tests\Mocks\ActorSchedule\SeamSidecarTransport;
use Dapr\Tests\Mocks\ActorSchedule\TurnOutcome;
use PHPUnit\Framework\Assert;
use Throwable;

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
    public function __construct(array $actors = ['SeamActor' => SeamActor::class], bool $brokenGuard = false)
    {
        $this->seams = new Seams();
        $this->world = new ActorWorld();
        $this->transport = new SeamSidecarTransport($this->world, $this->seams);
        $this->actorHandler = new ActorHandler($this->transport);
        $this->logger = new SeamLogger($this->world, $this->seams);
        $this->factory = new SeamObjectFactory($this->world, $this->seams, $this->actorHandler, $this->logger);
        $this->config = new ActorConfig($actors, keepActive: true)->cachedIn(SeamCache::class);
        $this->stateManager = new ActorStateManager($this->config, $this->factory, $this->logger);

        $runtimeClass = $brokenGuard ? BrokenGuardRuntime::class : ActorRuntime::class;
        $this->runtime = new $runtimeClass($this->config, $this->stateManager, $this->factory, $this->logger, $this->actorHandler);
    }

    public static function create(
        array $actors = ['SeamActor' => SeamActor::class],
        bool $brokenGuard = false,
    ): self {
        return new self($actors, $brokenGuard);
    }

    public function session(): ScheduleSession
    {
        return ScheduleExplorer::session(fn(string $fiber): null => $this->onFiberUnwound($fiber));
    }

    public function bindUnwindHandler(): Closure
    {
        return fn(string $fiber): null => $this->onFiberUnwound($fiber);
    }

    /**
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
