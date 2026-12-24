<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Timer;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasActor;
use Dapr\Tests\Fixtures\HostedActors\HostedNumericActor;
use Dapr\Tests\Fixtures\HostedActors\HostedScriptedLogger;
use DateInterval;
use Fiber;
use GuzzleHttp\Psr7\Response;
use RuntimeException;

final class DeactivationTargetTest extends HostedActorTestCase
{
    public function testTheDeactivateCallbackDeactivatesOnlyTheAddressedAlias(): void
    {
        HostedAliasActor::$writeOnDeactivation = true;
        $stack = $this->getHttpClientStack(array_fill(0, 4, new Response(204)));
        $handler = $this->handler($stack);
        $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        $this->call($handler, 'PUT', "/actors/AliasB/{$this->id}/method/put", '"b"');

        $response = $this->call($handler, 'DELETE', "/actors/AliasA/{$this->id}");

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(3, $stack->history);
        $commit = $stack->history[2]['request'];
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $commit);
        $this->assertRequestBody('[{"operation":"upsert","request":{"key":"value","value":"goodbye"}}]', $commit);
        $this->call($handler, 'PUT', "/actors/AliasB/{$this->id}/method/put", '"b2"');
        self::assertSame(2, HostedAliasActor::$activations, 'the other alias stays active');
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function typeArguments(): iterable
    {
        yield 'no type' => [null];
        yield 'activation alias' => ['AliasA'];
        yield 'other live activation type' => ['HostedDeclared'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typeArguments')]
    public function testDirectDeactivationOfAnOwnedInstanceUsesTheAliasItWasActivatedUnder(?string $actorType): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, [
            'AliasA' => HostedAliasActor::class,
            'HostedDeclared' => HostedAliasActor::class,
        ]);
        $alias = new ActorReference($this->id, 'AliasA');
        $declared = new ActorReference($this->id, 'HostedDeclared');
        $aliasActor = $this->put($runtime, $alias, 'a');
        $declaredActor = $this->put($runtime, $declared, 'd');

        $runtime->deactivateActor($aliasActor, $actorType);

        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame($declaredActor, $runtime->resolveActor($declared, fn($actor) => $actor), 'still active');
        self::assertNotSame($aliasActor, $runtime->resolveActor($alias, fn($actor) => $actor), 'activated afresh');
    }

    public function testAnUnownedInstanceDoesNotDeactivateTheLiveActivationItsIdentityCollidesWith(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $live = $this->put($runtime, $reference, 'a');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);

        $runtime->deactivateActor($stranger, 'AliasA');

        self::assertSame(1, HostedAliasActor::$deactivations, 'Unowned instance should run onDeactivation()');
        self::assertSame($live, $runtime->resolveActor($reference, fn($actor) => $actor), 'Live activation should stay active');
    }

    public function testTheDeactivateCallbackRoutesByTheInboundIdNotTheIdTheActorNormalizes(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->handler($stack, ['Numbered' => HostedNumericActor::class]);
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->paddedId}/method/put", '"padded"');
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->plainId}/method/put", '"plain"');
        $padded = $this->instance($handler, $this->paddedId);
        $plain = $this->instance($handler, $this->plainId);

        $response = $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($plain, $this->instance($handler, $this->plainId), 'Other actor ID should stay active');
        self::assertNotSame(
            $padded,
            $this->instance($handler, $this->paddedId),
            'Addressed actor ID should activate afresh',
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function deactivateCallbacks(): iterable
    {
        yield 'in a separate turn' => [false];
        yield 'inside a turn on the same actor' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deactivateCallbacks')]
    public function testTheDeactivateCallbackGoesThroughAnOverriddenDeactivateActorAndKeepsTheAddressedId(bool $nested): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime, $handler] = $this->recordingHost($stack, ['Numbered' => HostedNumericActor::class]);
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->paddedId}/method/put", '"padded"');
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->plainId}/method/put", '"plain"');
        $padded = $this->instance($handler, $this->paddedId);
        $plain = $this->instance($handler, $this->plainId);
        $delete = fn(): \Psr\Http\Message\ResponseInterface => $this->call(
            $handler,
            'DELETE',
            "/actors/Numbered/{$this->paddedId}",
        );

        if ($nested) {
            HostedNumericActor::$inTurn = static function () use ($delete): void {
                self::assertSame(200, $delete()->getStatusCode());
            };
            $response = $this->call($handler, 'PUT', "/actors/Numbered/{$this->paddedId}/method/reenter");
        } else {
            $response = $delete();
        }

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([[$this->plainId, 'Numbered']], $runtime->deactivations, 'Overridden deactivateActor() should be called');
        self::assertSame($plain, $this->instance($handler, $this->plainId), 'Other actor ID should stay active');
        self::assertNotSame($padded, $this->instance($handler, $this->paddedId), 'Addressed actor ID should activate afresh');
    }

    public function testAnOverriddenDeactivateActorDeactivatesTheAddressedIdOfAClonedInstance(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime, $handler] = $this->recordingHost(
            $stack,
            ['Numbered' => HostedNumericActor::class],
            cloneInstances: true,
        );
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->paddedId}/method/put", '"padded"');
        $clonedNumber = $this->instance($handler, $this->paddedId);
        self::assertSame($clonedNumber, $this->instance($handler, $this->plainId), 'Both IDs should come from one prototype');

        $response = $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([[$this->plainId, 'Numbered']], $runtime->deactivations, 'Overridden deactivateActor() should be called');
        self::assertSame([$this->paddedId], HostedNumericActor::$deactivatedIds, 'Only the addressed ID should deactivate');
    }

    public function testAnActivationThatAnUnownedInstanceStartsWhileDeactivatingIsRefusedUntilEvictionEnds(): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([new Response(204)]));
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $refusal = null;
        HostedAliasActor::$whileDeactivating = function () use ($runtime, $reference, &$refusal): void {
            HostedAliasActor::$whileDeactivating = null;
            $refusal = $this->refusal(fn(): Actor => $this->put($runtime, $reference, 'fresh'));
        };

        $runtime->deactivateActor($stranger, 'AliasA');

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertSame($reference, $refusal->reference);

        $fresh = $this->put($runtime, $reference, 'fresh');
        self::assertNotSame($stranger, $fresh);
        self::assertSame($fresh, $runtime->resolveActor($reference, fn($actor) => $actor), 'Fresh activation stays active');
    }

    public function testAnActivationOfTheSameInstanceThatItsOwnUnheldDeactivationStartsIsRefusedThenSequentiallyReused(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost($stack, ['AliasA' => HostedAliasActor::class], reuseInstances: true);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        $runtime->deactivateActor($actor);
        $refusal = null;
        HostedAliasActor::$whileDeactivating = function () use ($runtime, $reference, &$refusal): void {
            HostedAliasActor::$whileDeactivating = null;
            $refusal = $this->refusal(static fn(): mixed => $runtime->resolveActor($reference, fn($actor) => $actor));
        };

        $runtime->deactivateActor($actor, 'AliasA');

        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertSame($reference, $refusal->reference);
        self::assertSame(1, HostedAliasActor::$activations, 'Rejected activation must not run');

        self::assertSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor), 'sequential reuse succeeds');
        self::assertSame(2, HostedAliasActor::$activations, 're-activated cleanly after eviction ended');
    }

    public function testUnheldDeactivationReservesInstanceAgainstConcurrentReuseUnderAnotherKey(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost(
            $stack,
            [
                'AliasA' => HostedAliasActor::class,
                'AliasB' => HostedAliasActor::class,
            ],
            reuseInstances: true,
        );
        $refA = new ActorReference($this->id, 'AliasA');
        $refB = new ActorReference($this->id, 'AliasB');

        $actor = $this->put($runtime, $refA, 'a');
        $runtime->deactivateActor($actor);

        $dupDuringEvict = null;
        HostedAliasActor::$whileDeactivating = static function () use ($runtime, $refB, &$dupDuringEvict): void {
            HostedAliasActor::$whileDeactivating = null;
            try {
                $runtime->resolveActor($refB, static fn(Actor $a): Actor => $a);
            } catch (\Dapr\Exceptions\Internal\NotFound $dupDuringEvict) {
            }
        };

        $runtime->deactivateActor($actor, 'AliasA');
        self::assertInstanceOf(\Dapr\Exceptions\Internal\NotFound::class, $dupDuringEvict);
        self::assertStringContainsString('already held by live activation', $dupDuringEvict->getMessage());

        $crossKeyBusy = null;
        HostedAliasActor::$whileDeactivating = function () use ($runtime, $actor, &$crossKeyBusy): void {
            HostedAliasActor::$whileDeactivating = null;
            $crossKeyBusy = $this->refusal(static fn() => $runtime->deactivateActor($actor, 'AliasB'));
        };
        $runtime->deactivateActor($actor, 'AliasA');
        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $crossKeyBusy);
        self::assertSame('AliasA', $crossKeyBusy->reference->actorType);

        [$collisionRuntime] = $this->recordingHost(
            $this->getHttpClientStack([new Response(204), new Response(204)]),
            [
                'AliasA' => HostedAliasActor::class,
                'AliasB' => HostedAliasActor::class,
            ],
            collisionInstances: true,
        );
        $unheldForCollision = $collisionRuntime->resolveActor($refA, static fn(Actor $a): Actor => $a);
        $collisionRuntime->deactivateActor($unheldForCollision);

        $replacementTurn = new Fiber(static fn() => $collisionRuntime->resolveActor(
            $refA,
            static fn(Actor $replacement) => Fiber::suspend($replacement),
        ));
        $replacement = $replacementTurn->start();
        self::assertNotSame($unheldForCollision, $replacement);

        $dupDuringCollision = null;
        $sameKeyBusyAfterVacate = null;
        HostedAliasActor::$whileDeactivating = function () use (
            $collisionRuntime,
            &$replacementTurn,
            $unheldForCollision,
            $refB,
            &$dupDuringCollision,
            &$sameKeyBusyAfterVacate,
        ): void {
            HostedAliasActor::$whileDeactivating = null;
            $replacementTurn = null;

            $sameKeyBusyAfterVacate = $this->refusal(
                static fn() => $collisionRuntime->deactivateActor($unheldForCollision, 'AliasA'),
            );

            try {
                $collisionRuntime->resolveActor($refB, static fn(Actor $a): Actor => $a);
            } catch (\Dapr\Exceptions\Internal\NotFound $dupDuringCollision) {
            }
        };

        $collisionRuntime->deactivateActor($unheldForCollision, 'AliasA');
        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $sameKeyBusyAfterVacate);
        self::assertSame('AliasA', $sameKeyBusyAfterVacate->reference->actorType);
        self::assertInstanceOf(\Dapr\Exceptions\Internal\NotFound::class, $dupDuringCollision);

        self::assertSame($unheldForCollision, $collisionRuntime->resolveActor($refB, static fn(Actor $a): Actor => $a));
    }

    public function testOverlappingDeactivateCallbacksOnClonedInstancesEachDeactivateTheIdTheyAddressed(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        [$runtime, $handler] = $this->recordingHost(
            $stack,
            ['Numbered' => HostedNumericActor::class],
            cloneInstances: true,
        );
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->paddedId}/method/put", '"padded"');
        $this->instance($handler, $this->plainId);
        self::assertSame(
            [$this->paddedId, $this->plainId],
            HostedNumericActor::$activatedIds,
            'Both IDs should be active',
        );

        $runtime->beforeDeactivating = static fn() => Fiber::suspend();
        $padded = new Fiber(fn() => $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}"));
        $plain = new Fiber(fn() => $this->call($handler, 'DELETE', "/actors/Numbered/{$this->plainId}"));
        try {
            $padded->start();
            $plain->start();
            $padded->resume();
            self::assertSame(200, $padded->getReturn()->getStatusCode(), (string) $padded->getReturn()->getBody());
            $plain->resume();
        } finally {
            $runtime->beforeDeactivating = null;
        }

        self::assertSame(200, $plain->getReturn()->getStatusCode(), (string) $plain->getReturn()->getBody());
        self::assertSame([[$this->plainId, 'Numbered'], [$this->plainId, 'Numbered']], $runtime->deactivations);
        $this->instance($handler, $this->paddedId);
        $this->instance($handler, $this->plainId);
        self::assertSame(
            [$this->paddedId, $this->plainId, $this->paddedId, $this->plainId],
            HostedNumericActor::$activatedIds,
            'Both IDs should be deactivated and reactivated cleanly',
        );
    }

    public function testADeactivationInATurnThatTheDeactivateCallbackNestsDeactivatesTheActivationOfThatTurn(): void
    {
        $stack = $this->getHttpClientStack([]);
        [$runtime, $handler] = $this->recordingHost(
            $stack,
            ['Numbered' => HostedNumericActor::class],
            cloneInstances: true,
        );
        $padded = new ActorReference($this->paddedId, 'Numbered');
        $plain = new ActorReference($this->plainId, 'Numbered');
        $this->instance($handler, $this->paddedId);
        $this->instance($handler, $this->plainId);
        self::assertSame(
            [$this->paddedId, $this->plainId],
            HostedNumericActor::$activatedIds,
            'Both IDs should be active',
        );
        $afterNestedTurn = null;
        $runtime->beforeDeactivating = function () use ($runtime, $plain, &$afterNestedTurn): void {
            $runtime->beforeDeactivating = null;
            $runtime->resolveActor($plain, static fn(Actor $actor) => $runtime->deactivateActor($actor));
            $afterNestedTurn = HostedNumericActor::$deactivatedIds;
        };

        $response = $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            [$this->plainId],
            $afterNestedTurn,
            'After the nested turn ends, its own ID is deactivated and the addressed ID is not yet',
        );
        self::assertSame(
            [[$this->plainId, null], [$this->plainId, 'Numbered']],
            $runtime->deactivations,
            'Override should record the nested call before the callback',
        );
        self::assertSame([$this->plainId, $this->paddedId], HostedNumericActor::$deactivatedIds);
        $this->instance($handler, $this->paddedId);
        $this->instance($handler, $this->plainId);
        self::assertSame(
            [$this->paddedId, $this->plainId, $this->paddedId, $this->plainId],
            HostedNumericActor::$activatedIds,
            'Both IDs should be deactivated and reactivated cleanly',
        );
    }

    public function testAnActivationThatATurnEntersWhileItsDeactivationWaitsIsDeactivatedAfterThatTurnCommits(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $deactivation = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $turn = new Fiber(static fn(): mixed => $runtime->resolveActor($reference, static function (Actor $actor) use (
            $runtime,
        ): Actor {
            $runtime->doMethod($actor, 'put', 'b');
            Fiber::suspend();

            return $actor;
        }));

        $deactivation->start();
        $turn->start();
        $deactivation->resume();

        self::assertTrue($deactivation->isTerminated());
        self::assertCount(1, $stack->history, 'Turn should not have committed yet');

        $turn->resume();

        self::assertSame($actor, $turn->getReturn(), 'Turn should run on the activation being deactivated');
        self::assertCount(2, $stack->history);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $stack->history[1]['request']);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"b"}}]',
            $stack->history[1]['request'],
        );
        self::assertSame(1, HostedAliasActor::$deactivations, 'Deactivation hook should run once');
        self::assertNotSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor), 'Actor should reactivate');
    }

    public function testDeactivateActorWithInvalidUtf8TypeMapsUnheldToNotFoundButDeactivatesNewlyBoundOwner(): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([]), reuseInstances: true);
        $a = new ActorReference($this->id, 'AliasA');
        $actor = $runtime->resolveActor($a, static fn(Actor $actor): Actor => $actor);
        $runtime->deactivateActor($actor);
        self::assertSame(1, HostedAliasActor::$deactivations);

        $unheldError = null;
        try {
            $runtime->deactivateActor($actor, "\xFF");
        } catch (\Dapr\Exceptions\Internal\NotFound $unheldError) {
        }
        self::assertInstanceOf(\Dapr\Exceptions\Internal\NotFound::class, $unheldError);
        self::assertSame(1, HostedAliasActor::$deactivations);

        HostedAliasActor::$whileNaming = static function (): void {
            HostedAliasActor::$whileNaming = null;
            Fiber::suspend();
        };
        $deact = new Fiber(static fn() => $runtime->deactivateActor($actor, "\xFF"));
        $deact->start();
        self::assertTrue($deact->isSuspended());

        self::assertSame($actor, $runtime->resolveActor($a, static fn(Actor $actor): Actor => $actor));

        $deact->resume();
        self::assertTrue($deact->isTerminated());
        self::assertSame(
            2,
            HostedAliasActor::$deactivations,
            'bound owner was deactivated despite invalid fallback type',
        );
    }

    public function testAThrowingLoggerDuringUnheldLiveCollisionCompletesDeactivationAndKeepsTheLiveActivation(): void
    {
        $logger = new HostedScriptedLogger();
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($stack, logger: $logger);
        $reference = new ActorReference($this->id, 'AliasA');
        $live = $this->put($runtime, $reference, 'a');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $logger->next['warning'] = static fn(): never => throw new RuntimeException('logger down');

        $runtime->deactivateActor($stranger, 'AliasA');

        self::assertSame(1, HostedAliasActor::$deactivations, 'Unheld instance should run onDeactivation()');
        self::assertSame($live, $runtime->resolveActor($reference, fn($actor) => $actor), 'Live activation stays active');
    }

    /** @return iterable<string, array{string}> */
    public static function ownersTakenMeanwhile(): iterable
    {
        yield 'reserving activation' => ['reserved'];
        yield 'idle activation' => ['idle'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ownersTakenMeanwhile')]
    public function testADeactivationAddressesTheActivationThatTookTheInstanceWhileItsTypeWasAskedFor(string $owner): void
    {
        $runtime = $this->runtime(
            $this->getHttpClientStack([]),
            reuseInstances: true,
        );
        $a = new ActorReference($this->id, 'AliasA');
        $actor = $runtime->resolveActor($a, fn($actor) => $actor);
        $runtime->deactivateActor($actor);
        self::assertSame(1, HostedAliasActor::$deactivations, 'Runtime no longer holds the instance');
        HostedAliasActor::$whileNaming = static function (): void {
            HostedAliasActor::$whileNaming = null;
            Fiber::suspend();
        };
        $direct = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $direct->start();
        self::assertFalse($direct->isTerminated(), 'Deactivation should ask the instance for its type');

        $holder = null;
        if ($owner === 'reserved') {
            HostedAliasActor::$whileActivating = static function (): void {
                HostedAliasActor::$whileActivating = null;
                Fiber::suspend();
            };
            $holder = new Fiber(static fn(): mixed => $runtime->resolveActor($a, fn($actor) => $actor));
            $holder->start();
        } else {
            self::assertSame($actor, $runtime->resolveActor($a, fn($actor) => $actor), 'Factory should reuse it');
        }
        self::assertFalse($holder?->isTerminated() ?? false, 'Owner should still be waiting');
        $hooksBefore = HostedAliasActor::$deactivations;

        $refusal = null;
        try {
            while (!$direct->isTerminated()) {
                $direct->resume();
            }
        } catch (\Dapr\Exceptions\Internal\ActorBusy $refusal) {
        }
        while ($holder !== null && !$holder->isTerminated()) {
            $holder->resume();
        }

        if ($owner === 'idle') {
            self::assertNull($refusal);
            self::assertSame($hooksBefore + 1, HostedAliasActor::$deactivations, 'Owner should be deactivated');

            return;
        }
        self::assertInstanceOf(\Dapr\Exceptions\Internal\ActorBusy::class, $refusal);
        self::assertSame('AliasA', $refusal->reference->actorType);
        self::assertSame($hooksBefore, HostedAliasActor::$deactivations, 'No hook should run for the rejected call');
    }

    /** @return iterable<string, array{bool}> */
    public static function helperSetups(): iterable
    {
        yield 'helpers initialized by runtime' => [true];
        yield 'helpers left uninitialized' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('helperSetups')]
    public function testDeactivatingAClonedInstanceInATurnDeactivatesTheActivationOfThatTurn(bool $helpers): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $actors = ['AliasA' => HostedAliasActor::class, 'HostedDeclared' => HostedAliasActor::class];
        $runtime = $helpers
            ? $this->recordingHost($stack, $actors, cloneInstances: true)[0]
            : $this->runtime($stack, $actors, cloneInstances: true);
        $alias = new ActorReference($this->id, 'AliasA');
        $declared = new ActorReference($this->id, 'HostedDeclared');
        $declaredActor = $runtime->resolveActor($declared, static fn(Actor $actor): mixed => $actor);
        $aliasActor = $runtime->resolveActor($alias, static fn(Actor $actor): mixed => $actor);
        self::assertNotSame($declaredActor, $aliasActor, 'Each live activation holds its own cloned instance');
        if ($helpers) {
            HostedAliasActor::$whileDeactivating = static fn() => $aliasActor->createTimer(
                new Timer('deactivate', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'),
            );
        }

        $runtime->resolveActor($alias, static function (Actor $actor) use ($runtime, $declared): void {
            $runtime->resolveActor($declared, static fn(Actor $actor): mixed => $actor);
            $runtime->deactivateActor($actor);
        });

        self::assertSame(1, HostedAliasActor::$deactivations, 'the hook ran once');
        self::assertCount($helpers ? 1 : 0, $stack->history);
        if ($helpers) {
            self::assertSame(
                "/v1.0/actors/AliasA/{$this->id}/timers/deactivate",
                $stack->history[0]['request']->getUri()->getPath(),
                'Hook should address the alias of the turn',
            );
        }
        self::assertSame(2, HostedAliasActor::$activations);
        $runtime->resolveActor($declared, static fn(Actor $actor): mixed => $actor);
        self::assertSame(2, HostedAliasActor::$activations, 'Declared type should remain active');
        $runtime->resolveActor($alias, static fn(Actor $actor): mixed => $actor);
        self::assertSame(3, HostedAliasActor::$activations, 'Alias should reactivate');
    }

    private function instance(DaprAppHandler $handler, string $id): int
    {
        return (int) (string) $this->call($handler, 'PUT', "/actors/Numbered/{$id}/method/instance")->getBody();
    }
}
