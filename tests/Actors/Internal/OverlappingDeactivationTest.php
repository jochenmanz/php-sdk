<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasActor;
use Dapr\Tests\Fixtures\HostedActors\HostedScriptedLogger;
use Fiber;
use GuzzleHttp\Psr7\Response;
use RuntimeException;

final class OverlappingDeactivationTest extends HostedActorTestCase
{
    /** @return iterable<string, array{bool}> */
    public static function overlappingDeactivations(): iterable
    {
        yield 'direct' => [false];
        yield 'deactivate callback' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('overlappingDeactivations')]
    public function testOverlappingDeactivationsOfAnActivationRunTheHookOnce(bool $callback): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([new Response(204), new Response(204)]));
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $first = new Fiber(static fn() => $runtime->deactivateActor($actor));

        $first->start();
        $callback
            ? $runtime->resolveActor($reference, static fn(Actor $a) => $runtime->deactivateActor($a, 'AliasA'))
            : $runtime->deactivateActor($actor);
        $first->resume();

        self::assertTrue($first->isTerminated());
        self::assertSame(1, HostedAliasActor::$deactivations);
        $replacement = $this->put($runtime, $reference, 'r');
        self::assertNotSame($actor, $replacement);
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor), 'stays active');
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

        $deactivation->resume();
        self::assertTrue($deactivation->isTerminated());
        self::assertSame($actor, $turn->getReturn());
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"b"}}]',
            $stack->history[1]['request'],
        );
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertNotSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor), 'Actor should reactivate');
    }

    public function testASecondDeactivationOfAnUnheldInstanceIsRefusedWhileTheFirstRuns(): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([new Response(204)]));
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $first = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));

        $first->start();
        $refusal = $this->refusal(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        $first->resume();

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertTrue($first->isTerminated());
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertNotSame($stranger, $this->put($runtime, $reference, 'r'));
    }

    /** @return iterable<string, array{bool}> */
    public static function activationOutcomes(): iterable
    {
        yield 'activation succeeds' => [false];
        yield 'activation fails' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('activationOutcomes')]
    public function testADeactivationOfAnotherInstanceDoesNotDisturbARunningActivation(bool $fails): void
    {
        $logger = new HostedScriptedLogger();
        $runtime = $this->runtime($this->getHttpClientStack([new Response(204), new Response(204)]), logger: $logger);
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        HostedAliasActor::$whileActivating = static function () use ($fails): void {
            HostedAliasActor::$whileActivating = null;
            Fiber::suspend();
            if ($fails) {
                throw new RuntimeException('onActivation failed');
            }
        };
        $activation = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'r'));
        $activation->start();

        $runtime->deactivateActor($stranger, 'AliasA');

        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertTrue(array_any(
            $logger->records,
            static fn(array $r): bool => (
                $r['level'] === 'warning' && str_contains($r['message'], 'outside its active activation')
            ),
        ));
        $failure = null;
        try {
            $activation->resume();
        } catch (\Dapr\Exceptions\Internal\NotFound $failure) {
        }

        self::assertSame($fails ? 'onActivation failed' : null, $failure?->getPrevious()?->getMessage());
        $next = $this->put($runtime, $reference, 'next');
        self::assertSame(!$fails, $activation->isTerminated() && $failure === null && $activation->getReturn() === $next);
    }
}
