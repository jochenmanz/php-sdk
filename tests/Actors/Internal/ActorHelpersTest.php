<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasActor;
use Dapr\Tests\Fixtures\HostedActors\HostedBindingFactory;
use Dapr\Tests\Fixtures\HostedActors\HostedOverriddenInitActor;
use Dapr\Tests\Fixtures\HostedActors\HostedOwnInitActor;
use Dapr\Tests\Fixtures\HostedActors\HostedPropertyNameActor;
use DateInterval;
use Fiber;
use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedTraitActorApi
{
    public function ping(): string;
}

final class HostedTraitActor implements Actor, HostedTraitActorApi
{
    use ActorTrait;

    public function __construct(
        private string $id,
    ) {}

    #[\Override]
    public function getType(): string
    {
        return 'HostedTraitDeclared';
    }

    #[\Override]
    public function getId(): mixed
    {
        return $this->id;
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void {}

    #[\Override]
    public function onActivation(): void
    {
        $this->createReminder(new Reminder('wake', new DateInterval('PT1M'), data: null));
    }

    #[\Override]
    public function onDeactivation(): void {}

    public function ping(): string
    {
        return 'pong';
    }
}

final class ActorHelpersTest extends HostedActorTestCase
{
    public function testAHandlerTheObjectFactoryBoundIsKeptAndAddressesTheRegisteredAliasAndId(): void
    {
        HostedAliasActor::$timerOnActivation = true;
        $host = $this->getHttpClientStack([new Response(204)]);
        $custom = $this->getHttpClientStack([new Response(204)]);
        $factory = new HostedBindingFactory(new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($host->client),
            LoggerInterface::class => new NullLogger(),
        ]), $this->getNewActorHandler($custom->client));

        $response = $this->call(
            $this->handler($host, MemoryCache::class, factory: $factory),
            'PUT',
            "/actors/AliasA/{$this->id}/method/put",
            '"x"',
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertCount(1, $custom->history, 'Timer should use the handler bound by the object factory');
        $this->assertRequestMethod('POST', $custom->history[0]['request']);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/timers/tick", $custom->history[0]['request']);
        self::assertCount(1, $host->history, 'Host handler should only commit state');
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $host->history[0]['request']);
    }

    public function testATurnResumedInItsFiberAddressesItsOwnAliasWhileAnotherTurnWaits(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost(
            $stack,
            [
                'AliasA' => HostedAliasActor::class,
                'AliasB' => HostedAliasActor::class,
            ],
            cloneInstances: true,
        );
        $id = $this->id;
        $turn = static fn(string $alias, string $timer): Fiber => new Fiber(static fn() => $runtime->resolveActor(
            new ActorReference($id, $alias),
            static function (HostedAliasActor $actor) use ($timer): void {
                Fiber::suspend();
                $actor->createTimer(new Timer($timer, new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
            },
        ));
        $earlier = $turn('AliasA', 'earlier');
        $later = $turn('AliasB', 'later');

        $earlier->start();
        $later->start();
        $earlier->resume();
        $later->resume();

        self::assertSame(
            ["/v1.0/actors/AliasA/{$this->id}/timers/earlier", "/v1.0/actors/AliasB/{$this->id}/timers/later"],
            $this->paths($stack),
        );
    }

    public function testHelpersAddressTheEnclosingTurnAgainAfterANestedTurnThrows(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost(
            $stack,
            [
                'AliasA' => HostedAliasActor::class,
                'AliasB' => HostedAliasActor::class,
            ],
            cloneInstances: true,
        );

        $runtime->resolveActor(new ActorReference($this->id, 'AliasA'), function (HostedAliasActor $actor) use (
            $runtime,
        ): void {
            try {
                $runtime->resolveActor(
                    new ActorReference($this->id, 'AliasB'),
                    static function (HostedAliasActor $actor): never {
                        $actor->createTimer(
                            new Timer('nested', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'),
                        );

                        throw new \RuntimeException('the nested turn fails');
                    },
                );
            } catch (\RuntimeException) {
            }
            $actor->createTimer(new Timer('enclosing', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
        });

        self::assertSame(
            ["/v1.0/actors/AliasB/{$this->id}/timers/nested", "/v1.0/actors/AliasA/{$this->id}/timers/enclosing"],
            $this->paths($stack),
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function idleDeactivationSites(): iterable
    {
        yield 'outside any turn' => [false];
        yield 'inside a turn on the other alias' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('idleDeactivationSites')]
    public function testDeactivatingTheIdleAliasOfAClonedInstanceScopesItsHelpersToThatAlias(bool $insideTurn): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost(
            $stack,
            [
                'AliasA' => HostedAliasActor::class,
                'AliasB' => HostedAliasActor::class,
            ],
            cloneInstances: true,
        );
        $b = new ActorReference($this->id, 'AliasB');
        $actorA = $runtime->resolveActor(new ActorReference($this->id, 'AliasA'), fn($actor) => $actor);
        $actorB = $runtime->resolveActor($b, fn($actor) => $actor);
        self::assertNotSame($actorA, $actorB, 'Each live activation holds its own cloned instance');
        HostedAliasActor::$whileDeactivating = static fn() => $actorA->createTimer(
            new Timer('deactivate', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'),
        );

        if ($insideTurn) {
            $runtime->resolveActor($b, static function (HostedAliasActor $actor) use ($runtime, $actorA): void {
                $runtime->deactivateActor($actorA, 'AliasA');
                $actor->createTimer(new Timer('after', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
            });
        } else {
            $runtime->deactivateActor($actorA, 'AliasA');
        }

        self::assertSame(
            [
                "/v1.0/actors/AliasA/{$this->id}/timers/deactivate",
                ...($insideTurn ? ["/v1.0/actors/AliasB/{$this->id}/timers/after"] : []),
            ],
            $this->paths($stack),
        );
    }

    public function testTheHelpersOfAnInstanceAndOfItsCloneEachAddressTheirOwnTurn(): void
    {
        $stack = $this->getHttpClientStack(array_fill(0, 4, new Response(204)));
        [$runtime] = $this->recordingHost(
            $stack,
            [
                'AliasA' => HostedAliasActor::class,
                'AliasB' => HostedAliasActor::class,
            ],
            cloneInstances: true,
        );
        $timer = static fn(string $name): Timer => new Timer(
            $name,
            new DateInterval('PT1S'),
            new DateInterval('PT1M'),
            'put',
        );

        $runtime->resolveActor(new ActorReference($this->id, 'AliasA'), function (HostedAliasActor $original) use (
            $runtime,
            $timer,
        ): void {
            $original->createTimer($timer('before'));
            $runtime->resolveActor(
                new ActorReference($this->id, 'AliasB'),
                static function (HostedAliasActor $clone) use ($original, $timer): void {
                    self::assertNotSame($original, $clone, 'Factory should clone the instance');
                    $original->createTimer($timer('original'));
                    $clone->createTimer($timer('clone'));
                },
            );
            $original->createTimer($timer('after'));
        });

        self::assertSame(
            [
                "/v1.0/actors/AliasA/{$this->id}/timers/before",
                "/v1.0/actors/AliasA/{$this->id}/timers/original",
                "/v1.0/actors/AliasB/{$this->id}/timers/clone",
                "/v1.0/actors/AliasA/{$this->id}/timers/after",
            ],
            $this->paths($stack),
        );
    }

    public function testAnActorThatUsesActorTraitMayDeclareAPropertyNamedLikeTheRuntimeScope(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->handler($stack, MemoryCache::class, ['PropertyName' => HostedPropertyNameActor::class]);

        $response = $this->call($handler, 'PUT', "/actors/PropertyName/{$this->id}/method/own");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('["the actor\'s own"]', (string) $response->getBody());
        $this->assertRequestUri("/v1.0/actors/PropertyName/{$this->id}/reminders/wake", $stack->history[0]['request']);
    }

    public function testAFourArgumentRuntimeKeepsTheHandlerTheFactoryBoundAndAddressesTheRegisteredAliasAndId(): void
    {
        HostedAliasActor::$timerOnActivation = true;
        $host = $this->getHttpClientStack([new Response(204)]);
        $custom = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($host, boundHandler: $this->getNewActorHandler($custom->client));

        $this->put($runtime, new ActorReference($this->id, 'AliasA'), 'x');

        self::assertCount(1, $custom->history, 'Timer should use the handler bound by the factory');
        $this->assertRequestMethod('POST', $custom->history[0]['request']);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/timers/tick", $custom->history[0]['request']);
        self::assertCount(1, $host->history, 'State commit should use the host handler');
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $host->history[0]['request']);
    }

    public function testAnActorThatOverridesTheTraitInitIsLeftToSetUpItsOwnHelpers(): void
    {
        $handler = $this->handler($this->getHttpClientStack([]), MemoryCache::class, [
            'Overridden' => HostedOverriddenInitActor::class,
        ]);

        $response = $this->call($handler, 'PUT', "/actors/Overridden/{$this->id}/method/helpersBound");

        self::assertSame('false', (string) $response->getBody(), 'Neither its init() nor the trait method should run');
        self::assertSame(0, HostedOverriddenInitActor::$inits);
    }

    public function testATimerCreatedInOnActivationAddressesTheRegisteredAliasAndId(): void
    {
        HostedAliasActor::$timerOnActivation = true;
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);

        $response = $this->call(
            $this->handler($stack, MemoryCache::class),
            'PUT',
            "/actors/AliasA/{$this->id}/method/put",
            '"x"',
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $timer = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $timer);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/timers/tick", $timer);
    }

    public function testAnActorThatUsesActorTraitItselfGetsTheHelpersBeforeActivation(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->handler($stack, MemoryCache::class, ['TraitAlias' => HostedTraitActor::class]);

        $response = $this->call($handler, 'PUT', "/actors/TraitAlias/{$this->id}/method/ping");

        self::assertSame('"pong"', (string) $response->getBody());
        $this->assertRequestUri("/v1.0/actors/TraitAlias/{$this->id}/reminders/wake", $stack->history[0]['request']);
    }

    public function testAnUnrelatedInitMethodOfACustomActorIsNotCalled(): void
    {
        $stack = $this->getHttpClientStack([]);
        $handler = $this->handler($stack, MemoryCache::class, ['OwnInit' => HostedOwnInitActor::class]);

        $response = $this->call($handler, 'PUT', "/actors/OwnInit/{$this->id}/method/ping");

        self::assertSame('"pong"', (string) $response->getBody());
        self::assertSame(0, HostedOwnInitActor::$inits);
    }
}
