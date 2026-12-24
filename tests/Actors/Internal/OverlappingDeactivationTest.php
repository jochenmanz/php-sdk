<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasActor;
use Dapr\Tests\Fixtures\HostedActors\HostedFaultyFileCache;
use Dapr\Tests\Fixtures\HostedActors\HostedScriptedLogger;
use Dapr\Tests\Fixtures\HostedActors\HostedSuspendingFileCache;
use Fiber;
use GuzzleHttp\Psr7\Response;
use RuntimeException;

final class OverlappingDeactivationTest extends HostedActorTestCase
{
    public function testTheCallbackCannotActivateTheSameKeyWhileItsCacheIsBeingCleared(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->handler($stack, HostedSuspendingFileCache::class);
        $actorPath = "/actors/AliasA/{$this->id}";
        $putPath = $actorPath . '/method/put';
        self::assertSame(200, $this->call($handler, 'PUT', $putPath, '"a"')->getStatusCode());
        $deactivation = new Fiber(fn() => $this->call($handler, 'DELETE', $actorPath));
        $deactivation->start();

        try {
            $refused = $this->call($handler, 'PUT', $putPath, '"b"');
        } finally {
            $deactivation->resume();
        }

        self::assertSame(503, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertSame(200, $deactivation->getReturn()->getStatusCode());
        self::assertCount(1, $stack->history);
        self::assertSame([], $this->cacheFiles('AliasA'));
        self::assertSame(200, $this->call($handler, 'PUT', $putPath, '"b"')->getStatusCode());
        self::assertSame(['value' => 'b'], $this->cachedState('AliasA'));
    }

    public function testOnlyOneOfTwoOverlappingDeactivationsClearsTheCacheOfTheActivation(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedSuspendingFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $direct = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $callback =
            new Fiber(static fn(): mixed => $runtime->resolveActor($reference, static fn(Actor $actor) => $runtime->deactivateActor(
                $actor,
                $reference->actorType,
            )));

        $direct->start();
        $callback->start();
        self::assertTrue($callback->isTerminated(), 'Nested deactivation should return without re-running the hook');
        self::assertSame(0, HostedSuspendingFileCache::$clears, 'Outermost deactivation owns clearing');

        $direct->resume();
        self::assertFalse($direct->isTerminated(), 'Outermost deactivation should suspend in Clearing');
        $whileClearing = $this->refusal(fn(): Actor => $this->put($runtime, $reference, 'early'));
        $deactivateWhileClearing = $this->refusal(static fn() => $runtime->deactivateActor($actor));
        $direct->resume();
        $replacement = $this->put($runtime, $reference, 'r');

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $whileClearing);
        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $deactivateWhileClearing);
        self::assertTrue($direct->isTerminated());
        self::assertSame(1, HostedAliasActor::$deactivations, 'onDeactivation() ran once');
        self::assertSame(1, HostedSuspendingFileCache::$clears, 'cache cleared once');
        self::assertNotSame($actor, $replacement);
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'Replacement should keep its cache');
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor), 'Replacement stays active');
    }

    public function testAnEvictionThatFailsAfterTheCommitLeavesTheReplacementAlone(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedFaultyFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedFaultyFileCache::$failNextClear = true;
        HostedFaultyFileCache::$suspendNextReset = true;
        $turn = new Fiber(static fn(): mixed => $runtime->resolveActor($reference, static function (Actor $actor) use (
            $runtime,
        ): void {
            $runtime->doMethod($actor, 'put', 'b');
            $runtime->deactivateActor($actor);
        }));

        $failure = null;
        try {
            $turn->start();
        } catch (RuntimeException $failure) {
        }
        $replacement = $this->put($runtime, $reference, 'r');
        try {
            if (!$turn->isTerminated()) {
                $turn->resume();
            }
        } catch (RuntimeException $failure) {
        }

        self::assertSame('the cache store is unavailable', $failure?->getMessage());
        self::assertCount(3, $stack->history);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"b"}}]',
            $stack->history[1]['request'],
        );
        self::assertNotSame($actor, $replacement);
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor), 'still active');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the replacement keeps its cache');
    }

    public function testADeactivationThatEndsWhileTheOutermostTurnCommitsHappensAfterTheCommit(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), self::waitingSidecar(new Response(204))]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $deactivation = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $turn = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'b'));

        $deactivation->start();
        $turn->start();
        self::assertTrue($turn->isTerminated(), 'Nested turn should have finished its loan');
        self::assertCount(1, $stack->history, 'Outermost deactivation turn should not have committed yet');

        $deactivation->resume();
        self::assertFalse($deactivation->isTerminated(), 'Outermost commit should wait on the sidecar');
        self::assertSame([], $this->cacheFiles('AliasA'), 'Cache should be absent while the commit is in flight');

        $deactivation->resume();
        self::assertTrue($deactivation->isTerminated());
        self::assertSame($actor, $turn->getReturn());
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"b"}}]',
            $stack->history[1]['request'],
        );
        self::assertSame([], $this->cacheFiles('AliasA'), 'Cache should be cleared after the commit');
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertNotSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor), 'Actor should reactivate');
    }

    public function testOnlyOneOfTwoDeactivationsOfAnUnheldInstanceClearsTheCache(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedSuspendingFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $this->writeCache($reference, 'stale');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $first = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));

        $first->start();
        $duringHook = $this->refusal(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        $first->resume();
        self::assertFalse($first->isTerminated(), 'first deactivation suspends in clearActor()');
        $duringClear = $this->refusal(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        $first->resume();

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $duringHook);
        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $duringClear);
        self::assertTrue($first->isTerminated());
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame(1, HostedSuspendingFileCache::$clears);
        self::assertSame([], $this->cacheFiles('AliasA'));

        $replacement = $this->put($runtime, $reference, 'r');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the replacement keeps its cache');
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor));
    }

    public function testAnEvictionThatFailsAfterTheDeactivateCallbackCommittedAnswers500(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->handler($stack, HostedFaultyFileCache::class);
        $path = "/actors/AliasA/{$this->id}";
        self::assertSame(200, $this->call($handler, 'PUT', $path . '/method/put', '"a"')->getStatusCode());
        HostedFaultyFileCache::$failNextClear = true;

        $response = $this->call($handler, 'DELETE', $path);

        self::assertSame(500, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_CALLBACK_FAILED', (string) $response->getBody());
        self::assertSame(1, HostedAliasActor::$deactivations);
    }

    public function testADirectDeactivationOfAnInstanceWhoseCacheIsBeingClearedIsRefused(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime(
            $stack,
            ['AliasA' => HostedAliasActor::class, 'HostedDeclared' => HostedAliasActor::class],
            cacheClass: HostedSuspendingFileCache::class,
        );
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        $this->writeCache(new ActorReference($this->id, 'HostedDeclared'), 'd');
        $deactivation = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $deactivation->start();

        $refusal = $this->refusal(static fn() => $runtime->deactivateActor($actor));
        $deactivation->resume();

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertSame('AliasA', $refusal->reference->actorType);
        self::assertSame(1, HostedAliasActor::$deactivations, 'Hook should not run again');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'Declared type should keep its cache');
        self::assertSame([], $this->cacheFiles('AliasA'));
    }

    /** @return iterable<string, array{bool}> */
    public static function overlappingDeactivations(): iterable
    {
        yield 'direct' => [false];
        yield 'deactivate callback' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('overlappingDeactivations')]
    public function testADeactivationWhoseHookReturnsAfterAnotherClearedTheActivationLeavesTheKeyAlone(bool $callback): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedSuspendingFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $first = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $deactivate = static fn(): mixed => $callback
            ? $runtime->resolveActor($reference, static fn(Actor $a) => $runtime->deactivateActor($a, 'AliasA'))
            : $runtime->deactivateActor($actor);

        $first->start();
        $deactivate();
        self::assertSame(1, HostedAliasActor::$deactivations, 'Overlapping deactivation must not re-run the hook');
        self::assertSame(0, HostedSuspendingFileCache::$clears, 'Overlapping deactivation must not clear the cache');

        $first->resume();
        self::assertFalse($first->isTerminated(), 'First deactivation now owns Clearing');
        $refusal = $this->refusal($deactivate);
        $first->resume();

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertTrue($first->isTerminated());
        self::assertSame(1, HostedSuspendingFileCache::$clears);
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('AliasA'));
        $replacement = $this->put($runtime, $reference, 'r');
        self::assertNotSame($actor, $replacement);
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
    }

    /** @return iterable<string, array{bool}> */
    public static function clearingMoments(): iterable
    {
        yield 'during first hook' => [false];
        yield 'during first cache clear' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('clearingMoments')]
    public function testADeactivationOfAnUnheldInstanceLeavesTheKeyAloneOnceAnotherClearedIt(bool $duringClearing): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([new Response(
            204,
        )]), cacheClass: HostedSuspendingFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $this->writeCache($reference, 'stale');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $first = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));

        $first->start();
        if ($duringClearing) {
            $first->resume();
            self::assertFalse($first->isTerminated(), 'First deactivation is clearing the cache');
        }
        $refusal = $this->refusal(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        while (!$first->isTerminated()) {
            $first->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame(1, HostedSuspendingFileCache::$clears);
        self::assertSame([], $this->cacheFiles('AliasA'));
        self::assertNotSame($stranger, $this->put($runtime, $reference, 'r'));
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
    }

    /** @return iterable<string, array{bool}> */
    public static function activationOutcomes(): iterable
    {
        yield 'activation succeeds' => [false];
        yield 'activation fails' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('activationOutcomes')]
    public function testADeactivationThatEndsWhileTheKeyActivatesLeavesTheCacheToThatActivation(bool $fails): void
    {
        $logger = new HostedScriptedLogger();
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedSuspendingFileCache::class, logger: $logger);
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger1 = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $stranger2 = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $this->writeCache($reference, 'stale');
        HostedAliasActor::$whileActivating = static function () use ($fails): void {
            HostedAliasActor::$whileActivating = null;
            Fiber::suspend();
            if ($fails) {
                throw new RuntimeException('onActivation failed');
            }
        };
        $activation = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'r'));
        $activation->start();

        HostedAliasActor::$whileDeactivating = static fn() => Fiber::suspend();
        $deactivations = [
            new Fiber(static fn() => $runtime->deactivateActor($stranger1, 'AliasA')),
            new Fiber(static fn() => $runtime->deactivateActor($stranger2, 'AliasA')),
        ];
        foreach ($deactivations as $deactivation) {
            $deactivation->start();
        }
        HostedAliasActor::$whileDeactivating = null;
        foreach ($deactivations as $deactivation) {
            $deactivation->resume();
            self::assertTrue($deactivation->isTerminated(), 'Deactivation should leave the key to its activation');
        }
        self::assertSame(0, HostedSuspendingFileCache::$clears);

        $failure = null;
        $whileClearing = null;
        try {
            $activation->resume();
            if (!$activation->isTerminated()) {
                $whileClearing = $this->refusal(fn(): Actor => $this->put($runtime, $reference, 'early'));
                $activation->resume();
            }
        } catch (\Dapr\Exceptions\Internal\NotFound $failure) {
        }

        if (!$fails) {
            self::assertNull($failure);
            self::assertSame(0, HostedSuspendingFileCache::$clears);
            self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'Activation should keep its cache');
            self::assertTrue(
                array_any(
                    $logger->records,
                    static fn(array $r): bool => $r['level'] === 'warning'
                    && str_contains($r['message'], 'outside its active activation'),
                ),
                'logs a warning when a colliding unheld deactivation ran during activation',
            );

            return;
        }

        self::assertInstanceOf(\Dapr\Exceptions\Internal\NotFound::class, $failure);
        self::assertSame('onActivation failed', $failure->getPrevious()?->getMessage(), 'Root error should be preserved');
        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $whileClearing, 'Rejected while clearing');
        self::assertSame(1, HostedSuspendingFileCache::$clears, 'Cleared once for both deactivations');
        self::assertSame([], $this->cacheFiles('AliasA'), 'No turn should read the stale cache');
        self::assertCount(0, $stack->history);
    }

    public function testADeactivationThatEndsWhileAFailedActivationIsLoggedClearsTheCacheOnce(): void
    {
        $logger = new HostedScriptedLogger();
        $runtime = $this->runtime(
            $this->getHttpClientStack([new Response(204)]),
            cacheClass: HostedFaultyFileCache::class,
            logger: $logger,
        );
        $reference = new ActorReference($this->id, 'AliasA');
        [$deactivation, $activation] = $this->failingActivationWithUnheldDeactivation($runtime, $reference);
        $logger->next['critical'] = static fn() => Fiber::suspend();

        $activation->resume();
        self::assertFalse($activation->isTerminated(), 'Logger should be suspended');
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'Failed activation should clear the cache once');
        $deactivation->resume();
        self::assertTrue($deactivation->isTerminated());
        self::assertTrue($activation->isSuspended());
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'Unheld deactivation must not clear again');
        self::assertSame([], $this->cacheFiles('AliasA'));
        $failure = null;
        try {
            $activation->resume();
        } catch (\Dapr\Exceptions\Internal\NotFound $failure) {
        }

        self::assertSame('onActivation failed', $failure?->getPrevious()?->getMessage());
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts);
        self::assertSame([], $this->cacheFiles('AliasA'));
        $this->put($runtime, $reference, 'r');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
    }

    /** @return iterable<string, array{bool}> */
    public static function clearedKeys(): iterable
    {
        yield 'idle activation' => [false];
        yield 'vacant key for unheld instance' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('clearedKeys')]
    public function testAClearingThatFailsWhileAnotherDeactivationWaitsReportsEachFailureToItsOwnCaller(bool $vacant): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedFaultyFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $vacant
            ? $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor)
            : $this->put($runtime, $reference, 'a');
        if ($vacant) {
            $this->writeCache($reference, 'stale');
        }
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $first = new Fiber(static fn() => $runtime->deactivateActor($actor, 'AliasA'));
        $first->start();
        HostedFaultyFileCache::$failNextClear = true;

        $secondBusy = $this->refusal(static fn() => $runtime->deactivateActor($actor, 'AliasA'));
        if ($vacant) {
            self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $secondBusy);
        } else {
            self::assertNull($secondBusy, 'Second deactivation should nest on the live activation without error');
        }

        $firstFailure = null;
        try {
            $first->resume();
        } catch (RuntimeException $firstFailure) {
        }

        self::assertSame('the cache store is unavailable', $firstFailure?->getMessage());
        self::assertTrue($first->isTerminated());
        self::assertSame(1, HostedAliasActor::$deactivations, 'onDeactivation() ran once');
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'Failed clear should be attempted once');

        $replacement = $this->put($runtime, $reference, 'r');
        self::assertSame(2, HostedFaultyFileCache::$clearAttempts, 'Dirty key should clear stale cache before reading');
        self::assertNotSame($actor, $replacement);
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor), 'still active');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the replacement keeps its cache');
    }
}
