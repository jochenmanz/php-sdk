<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Tests\Mocks\FileCache;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasActor;
use Dapr\Tests\Fixtures\HostedActors\HostedScriptedLogger;
use Dapr\Tests\Mocks\MockedHttpClientContainer;
use Fiber;
use GuzzleHttp\Psr7\Response;
use RuntimeException;

final class BusyActorTest extends HostedActorTestCase
{
    public function testATurnThatArrivesWhileADeactivatedActivationCommitsIsRefusedAndItsRetrySendsItsWrite(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(204),
            self::waitingSidecar(new Response(204)),
            new Response(204),
            new Response(204),
        ]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $deactivation = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $turnB = new Fiber(static fn(): mixed => $runtime->resolveActor($reference, static function (Actor $actor) use (
            $runtime,
        ): void {
            $runtime->doMethod($actor, 'put', 'b');
            Fiber::suspend();
        }));

        $deactivation->start();
        $turnB->start();
        $deactivation->resume();
        $turnB->resume();
        self::assertFalse($turnB->isTerminated(), 'Turn B should wait for the sidecar to accept its commit');

        $turnC = $this->startTurnC($runtime, $reference, 'c');
        $this->put($runtime, new ActorReference($this->id, 'AliasB'), 'other');
        $turnB->resume();

        self::assertTrue($turnB->isTerminated());
        $this->assertTurnCWasRefused($turnC, $reference, $stack);
        self::assertCount(3, $stack->history);
        $this->assertRequestUri("/v1.0/actors/AliasB/{$this->id}/state", $stack->history[1]['request']);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"b"}}]',
            $stack->history[2]['request'],
        );
        self::assertSame([], $this->cacheFiles('AliasA'), 'Turn B committed and dropped the activation');
        self::assertSame(['value' => 'other'], $this->cachedState('AliasB'), 'Other key should not be rejected');

        self::assertNotSame($actor, $this->put($runtime, $reference, 'c'), 'Retry should reactivate');
        self::assertSame(3, HostedAliasActor::$activations, 'AliasA twice, AliasB once');
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertCount(4, $stack->history);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $stack->history[3]['request']);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"c"}}]',
            $stack->history[3]['request'],
        );
    }

    #[\PHPUnit\Framework\Attributes\TestWith([204, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([500, true])]
    public function testATurnThatArrivesWhileAnOutermostTurnCommitsIsRefusedUntilTheCommitEnded(
        int $commitStatus,
        bool $freshAfterwards,
    ): void {
        $stack = $this->getHttpClientStack([
            new Response(204),
            self::waitingSidecar(new Response($commitStatus)),
            new Response(204),
        ]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        $turnB = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'b'));

        $turnB->start();
        $turnC = $this->startTurnC($runtime, $reference, 'c');
        $failure = null;
        try {
            $turnB->resume();
        } catch (\Dapr\Exceptions\DaprException $failure) {
        }

        $this->assertTurnCWasRefused($turnC, $reference, $stack);
        self::assertCount(2, $stack->history);
        self::assertSame($commitStatus !== 204, $failure !== null, 'Turn B should fail if and only if its commit fails');
        $retried = $this->put($runtime, $reference, 'c');
        self::assertSame($freshAfterwards, $retried !== $actor);
        self::assertCount(3, $stack->history);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"c"}}]',
            $stack->history[2]['request'],
        );
        self::assertSame(['value' => 'c'], $this->cachedState('AliasA'));
    }

    public function testDirectDeactivationDuringCommitIsRefusedBeforeItsHookRuns(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(204),
            self::waitingSidecar(new Response(204)),
        ]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        $turn = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'b'));
        $turn->start();

        $refusal = null;
        try {
            $runtime->deactivateActor($actor);
        } catch (\Dapr\Exceptions\Internal\ActorBusy $busy) {
            $refusal = $busy;
        } finally {
            $turn->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertSame($reference, $refusal->reference);
        self::assertSame(0, HostedAliasActor::$deactivations);
        self::assertSame(['value' => 'b'], $this->cachedState('AliasA'));
        $runtime->deactivateActor($actor);
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('AliasA'));
    }

    public function testTheCallbackOfATurnThatArrivesWhileAnOutermostTurnCommitsAnswers503(): void
    {
        $stack = $this->getHttpClientStack([
            self::waitingSidecar(new Response(204)),
            new Response(204),
        ]);
        $handler = $this->handler($stack, FileCache::class);
        $path = "/actors/AliasA/{$this->id}/method/put";
        $turnB = new Fiber(fn() => $this->call($handler, 'PUT', $path, '"b"'));

        $turnB->start();
        $refused = $this->call($handler, 'PUT', $path, '"c"');
        $turnB->resume();

        self::assertSame(503, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertStringContainsString('ERR_ACTOR_BUSY', (string) $refused->getBody());
        self::assertSame(200, $turnB->getReturn()->getStatusCode());
        self::assertCount(1, $stack->history, 'Rejected turn must not send requests');

        self::assertSame(200, $this->call($handler, 'PUT', $path, '"c"')->getStatusCode());
        self::assertCount(2, $stack->history);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"c"}}]',
            $stack->history[1]['request'],
        );
        self::assertSame(1, HostedAliasActor::$activations, 'Retry should reuse the same activation');
    }

    public function testABusyCallThatAnActorMakesAndDoesNotHandleFailsItsCallback(): void
    {
        $stack = $this->getHttpClientStack([self::waitingSidecar(new Response(204)), new Response(204)]);
        [$runtime, $handler] = $this->recordingHost($stack, [
            'AliasA' => HostedAliasActor::class,
            'AliasB' => HostedAliasActor::class,
        ]);
        $other = new ActorReference($this->id, 'AliasB');
        $turnB = new Fiber(fn(): Actor => $this->put($runtime, $other, 'b'));
        $turnB->start();
        HostedAliasActor::$betweenTimers = static fn(): mixed => $runtime->resolveActor($other, static fn() => null);

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/timers");
        $turnB->resume();

        self::assertSame(500, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_CALLBACK_FAILED', (string) $response->getBody());
        self::assertContains("/v1.0/actors/AliasA/{$this->id}/timers/before", $this->paths($stack));
    }

    public function testABusyCallThatOnActivationMakesFailsTheActivation(): void
    {
        $stack = $this->getHttpClientStack([self::waitingSidecar(new Response(204))]);
        [$runtime, $handler] = $this->recordingHost($stack, [
            'AliasA' => HostedAliasActor::class,
            'AliasB' => HostedAliasActor::class,
        ]);
        $other = new ActorReference($this->id, 'AliasB');
        $turnB = new Fiber(fn(): Actor => $this->put($runtime, $other, 'b'));
        $turnB->start();
        HostedAliasActor::$whileActivating = static fn(): mixed => $runtime->resolveActor($other, static fn() => null);

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        HostedAliasActor::$whileActivating = null;
        $turnB->resume();

        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $response->getBody());
    }

    public function testATurnThatArrivesWhileItsActorActivatesIsRefused(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        HostedAliasActor::$whileActivating = static function (): void {
            HostedAliasActor::$whileActivating = null;
            Fiber::suspend();
        };
        $first = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'a'));
        $first->start();

        $refusal = $this->refusal(fn(): Actor => $this->put($runtime, $reference, 'b'));
        $first->resume();

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertSame(1, HostedAliasActor::$activations);
        self::assertSame(
            $first->getReturn(),
            $this->put($runtime, $reference, 'b'),
            'Retry should run on the existing activation',
        );
        self::assertSame(['value' => 'b'], $this->cachedState('AliasA'));
    }

    /** @return iterable<string, array{bool}> */
    public static function activationHosts(): iterable
    {
        yield 'callback with helpers' => [true];
        yield 'four-argument runtime without helpers' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('activationHosts')]
    public function testADeactivationOfItselfThatOnActivationRequestsIsRefusedUnderItsKey(bool $callback): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $this->writeCache(new ActorReference($this->id, 'HostedDeclared'), 'd');
        $reference = new ActorReference($this->id, 'AliasA');
        [$runtime, $handler] = $callback
            ? $this->recordingHost($stack, ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class])
            : [$this->runtime($stack), null];
        HostedAliasActor::$whileActivating = static function (Actor $self) use ($runtime): void {
            HostedAliasActor::$whileActivating = null;
            $runtime->deactivateActor($self);
        };

        if ($handler !== null) {
            $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
            self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
            self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $response->getBody());
        } else {
            $failure = null;
            try {
                $this->put($runtime, $reference, 'a');
            } catch (\Dapr\Exceptions\Internal\NotFound $failure) {
            }
            $busy = $failure?->getPrevious();
            self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $busy);
            self::assertSame($reference->actorType, $busy->reference->actorType);
        }

        self::assertSame(0, HostedAliasActor::$deactivations, 'No hook should have run');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'Declared type should keep its cache');
        self::assertCount(0, $stack->history);
        $this->put($runtime, $reference, 'a');
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));
    }

    public function testADeactivationThatOnActivationRequestsOnAReusedInstanceAddressesTheKeyBeingActivated(): void
    {
        $logger = new HostedScriptedLogger();
        $runtime = $this->runtime($this->getHttpClientStack([]), reuseInstances: true, logger: $logger);
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        $actor = $runtime->resolveActor($b, fn($actor) => $actor);
        $this->writeCache($b, 'b');
        $hookRan = false;
        HostedAliasActor::$whileActivating = static function () use (&$hookRan): void {
            HostedAliasActor::$whileActivating = null;
            $hookRan = true;
        };

        $failure = null;
        try {
            $runtime->resolveActor($a, fn($actor) => $actor);
        } catch (\Dapr\Exceptions\Internal\NotFound $failure) {
        }

        self::assertInstanceOf(\Dapr\Exceptions\Internal\NotFound::class, $failure);
        self::assertStringContainsString('AliasB', $failure->getMessage());
        self::assertFalse($hookRan, 'onActivation() did not run for the duplicate instance');
        self::assertSame(1, HostedAliasActor::$activations);
        self::assertSame(0, HostedAliasActor::$deactivations);
        self::assertTrue(array_any(
            $logger->records,
            static fn(array $r): bool => $r['level'] === 'critical'
            && str_contains((string) ($r['context']['owner'] ?? ''), 'AliasB'),
        ));
        self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));
        self::assertSame($actor, $runtime->resolveActor($b, fn($actor) => $actor), 'AliasB stays active');
    }

    public function testADeactivationOfAnInstanceWhileItIsActivatedIsRefused(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($stack, reuseInstances: true);
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        $this->writeCache(new ActorReference($this->id, 'HostedDeclared'), 'd');
        $instance = null;
        HostedAliasActor::$whileActivating = static function (Actor $self) use (&$instance): void {
            HostedAliasActor::$whileActivating = null;
            $instance = $self;
            Fiber::suspend();
        };
        $activation = new Fiber(fn(): Actor => $this->put($runtime, $a, 'a'));
        $activation->start();
        self::assertInstanceOf(HostedAliasActor::class, $instance);

        $refusal = null;
        $duplicate = null;
        try {
            $refusal = $this->refusal(static fn() => $runtime->deactivateActor($instance));
            try {
                $runtime->resolveActor($b, fn($actor) => $actor);
            } catch (\Dapr\Exceptions\Internal\NotFound $duplicate) {
            }
        } finally {
            $activation->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertSame($a, $refusal->reference);
        self::assertInstanceOf(\Dapr\Exceptions\Internal\NotFound::class, $duplicate);
        self::assertStringContainsString('AliasA', $duplicate->getMessage());
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'Turn should have run after activation');
        self::assertSame(0, HostedAliasActor::$deactivations, 'No hook should have run');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'Declared type should keep its cache');
        self::assertSame($instance, $activation->getReturn(), 'Activation should have completed');
    }

    public function testABusyActorThatAResolveActorOverrideResolvesFailsTheCallback(): void
    {
        $stack = $this->getHttpClientStack([self::waitingSidecar(new Response(204))]);
        [$runtime, $handler] = $this->recordingHost($stack, [
            'AliasA' => HostedAliasActor::class,
            'AliasB' => HostedAliasActor::class,
        ]);
        $other = new ActorReference($this->id, 'AliasB');
        $turnB = new Fiber(fn(): Actor => $this->put($runtime, $other, 'b'));
        $turnB->start();
        $work = [];
        $runtime->beforeResolving = static function (ActorReference $reference) use ($runtime, $other, &$work): void {
            $work[] = "{$reference->actorType}/{$reference->id}";
            $runtime->resolveActor($other, static fn() => null);
        };

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        $turnB->resume();

        self::assertSame(["AliasA/{$this->id}"], $work, 'Override should run before the busy call');
        self::assertSame(500, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_CALLBACK_FAILED', (string) $response->getBody());
    }

    public function testTheCallbackThroughARuntimeSubclassAnswers503WhenItsOwnCallIsRefused(): void
    {
        $stack = $this->getHttpClientStack([self::waitingSidecar(new Response(204)), new Response(204)]);
        [$runtime, $handler] = $this->recordingHost($stack, ['AliasA' => HostedAliasActor::class]);
        $reference = new ActorReference($this->id, 'AliasA');
        $path = "/actors/AliasA/{$this->id}/method/put";
        $turn = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'a'));
        $turn->start();

        $refused = $this->call($handler, 'PUT', $path, '"b"');
        $turn->resume();

        self::assertSame(503, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertStringContainsString('ERR_ACTOR_BUSY', (string) $refused->getBody());
        self::assertSame(200, $this->call($handler, 'PUT', $path, '"b"')->getStatusCode(), 'Retry should succeed');
    }

    public function testABusyCallThatTheLoggerMakesWhileAnActivationFailsIsNotTheCallbacksRefusal(): void
    {
        $logger = new HostedScriptedLogger();
        $stack = $this->getHttpClientStack([self::waitingSidecar(new Response(204))]);
        [$runtime, $handler] = $this->recordingHost(
            $stack,
            ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class],
            logger: $logger,
        );
        $other = new ActorReference($this->id, 'AliasB');
        $turnB = new Fiber(fn(): Actor => $this->put($runtime, $other, 'b'));
        $turnB->start();
        HostedAliasActor::$whileActivating = static function (): never {
            HostedAliasActor::$whileActivating = null;
            throw new RuntimeException('onActivation failed');
        };
        $busy = null;
        $logger->next['critical'] = static function () use ($runtime, $other, &$busy): void {
            try {
                $runtime->resolveActor($other, static fn() => null);
            } catch (\Dapr\Exceptions\Internal\ActorBusy $busy) {
                throw $busy;
            }
        };

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        $turnB->resume();

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $busy, 'Logger encountered a busy actor');
        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $response->getBody());
    }

    /**
     * @return Fiber Returns the refusal, or null when the turn ended successfully
     */
    private function startTurnC(ActorRuntime $runtime, ActorReference $reference, string $value): Fiber
    {
        $turn = new Fiber(static function () use ($runtime, $reference, $value): ?\Dapr\Exceptions\Internal\ActorBusy {
            try {
                $runtime->resolveActor($reference, static function (Actor $actor) use ($runtime, $value): void {
                    $runtime->doMethod($actor, 'put', $value);
                    Fiber::suspend();
                });
            } catch (\Dapr\Exceptions\Internal\ActorBusy $busy) {
                return $busy;
            }

            return null;
        });
        $turn->start();

        return $turn;
    }

    private function assertTurnCWasRefused(
        Fiber $turnC,
        ActorReference $reference,
        MockedHttpClientContainer $stack,
    ): void {
        if (!$turnC->isTerminated()) {
            $turnC->resume();
        }
        $sent = array_map(static function (array $entry): string {
            $body = $entry['request']->getBody();
            $sent = (string) $body;
            $body->rewind();

            return $sent;
        }, $stack->history);

        self::assertInstanceOf(
            \Dapr\Exceptions\Internal\ActorBusy::class,
            $turnC->getReturn(),
            'Turn C unexpectedly succeeded; sidecar received ' . json_encode($sent),
        );
        self::assertSame($reference, $turnC->getReturn()->reference);
    }
}
