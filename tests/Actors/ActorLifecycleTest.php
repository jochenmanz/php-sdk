<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Actors\ObjectFactory;
use Dapr\Actors\Timer;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Fixtures\AppCallback\TopicLogger;
use Dapr\Tests\Fixtures\HostedActors\HostedReusingFactory;
use DateInterval;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

final class LifecycleState
{
    public ?string $value = null;
}

#[ActorInterface]
interface LifecycleActorApi
{
    public function put(?string $value): void;

    public function startTimer(string $name): void;
}

/** Declares another type than the one it is registered under, and leaves out leading zeros of its ID. */
final class LifecycleActor extends Actor implements LifecycleActorApi
{
    /** @var list<string> */
    public static array $log = [];
    public static ?Closure $onActivation = null;
    public static ?Closure $onDeactivation = null;

    #[\Override]
    public function getType(): string
    {
        return 'Declared';
    }

    #[\Override]
    public function getId(): string
    {
        return (string) (int) $this->id;
    }

    #[\Override]
    public function onActivation(): void
    {
        self::$log[] = 'activated';
        (self::$onActivation ?? static fn(): null => null)($this);
    }

    #[\Override]
    public function onDeactivation(): void
    {
        self::$log[] = 'deactivated';
        $this->put('goodbye');
        (self::$onDeactivation ?? static fn(): null => null)();
    }

    #[\Override]
    public function put(?string $value): void
    {
        $this->state(LifecycleState::class)->value = $value ?? 'nothing';
    }

    #[\Override]
    public function startTimer(string $name): void
    {
        $this->createTimer(new Timer($name, new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
    }
}

final class ActorWithoutItsDependency extends Actor
{
    public function __construct(string $id, string $cannotBeResolved)
    {
        parent::__construct($id);
    }
}

/**
 * Activation and deactivation, and which actor they concern, as the sidecar sees it. The actors are kept in memory.
 */
class ActorLifecycleTest extends TestCase
{
    private FakeSidecar $sidecar;

    #[\Override]
    protected function setUp(): void
    {
        LifecycleActor::$log = [];
        LifecycleActor::$onActivation = LifecycleActor::$onDeactivation = null;
        $this->sidecar = new FakeSidecar();
    }

    /** @return iterable<string, array{string}> */
    public static function otherActors(): iterable
    {
        yield 'other type, same class and ID' => ['B/007'];
        yield 'ID that the actor takes for the same' => ['A/7'];
    }

    #[DataProvider('otherActors')]
    public function testOnlyTheAddressedActorIsDeactivatedAndItsLastWriteIsSaved(string $other): void
    {
        $app = $this->app();
        self::assertSame(200, $this->put($app, 'A/007', 'a')->getStatusCode());
        self::assertSame(200, $this->put($app, $other, 'other')->getStatusCode());

        self::assertSame(200, $this->deactivate($app, 'A/007')->getStatusCode());

        self::assertSame(['A/007' => 'goodbye', $other => 'other'], $this->saved());
        $this->put($app, $other, 'still active');
        self::assertSame(['activated', 'activated', 'deactivated'], LifecycleActor::$log);
        $this->put($app, 'A/007', 'again');
        self::assertSame('activated', LifecycleActor::$log[3] ?? null);
    }

    public function testAnActorWhoseOnDeactivationFailsIsStillForgotten(): void
    {
        LifecycleActor::$onDeactivation = static fn(): never => throw new RuntimeException('no');
        $app = $this->app();
        $this->put($app, 'A/1', 'kept');

        self::assertSame(500, $this->deactivate($app, 'A/1')->getStatusCode());

        self::assertSame(['A/1' => 'kept'], $this->saved());
        self::assertSame(200, $this->put($app, 'A/1', 'next')->getStatusCode());
        self::assertSame(['activated', 'deactivated', 'activated'], LifecycleActor::$log);
    }

    public function testAnActorThatEndsWhileAWorkerDeactivatesTheOthersIsNotDeactivatedTwice(): void
    {
        $app = $this->app();
        $this->put($app, 'A/1', 'a');
        $this->put($app, 'A/2', 'b');
        LifecycleActor::$log = [];
        LifecycleActor::$onDeactivation = function () use ($app): void {
            LifecycleActor::$onDeactivation = null;
            $this->deactivate($app, 'A/2');
        };

        $app->deactivateActors();

        self::assertSame(['deactivated', 'deactivated'], LifecycleActor::$log);
    }

    public function testAnActorWhoseActivationFailedIsActivatedAgainByTheNextCall(): void
    {
        LifecycleActor::$onActivation = static fn(): never => throw new RuntimeException('no');
        $logger = new TopicLogger();
        $app = $this->app(logger: $logger);

        $response = $this->put($app, 'A/1', 'lost');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $response->getBody());
        self::assertSame([], $this->saved());
        [, , $logged] = $logger->records[0];
        self::assertSame(['A', '1', 'no'], [$logged['type'], $logged['id'], $logged['exception']->getMessage()]);
        LifecycleActor::$onActivation = null;
        self::assertSame(200, $this->put($app, 'A/1', 'saved')->getStatusCode());
        self::assertSame(['A/1' => 'saved'], $this->saved());
    }

    /** @return iterable<string, array{string}> */
    public static function impossibleActors(): iterable
    {
        yield 'missing dependency' => ['Broken/1'];
        yield 'ID that is not UTF-8' => ['A/%FF'];
    }

    #[DataProvider('impossibleActors')]
    public function testAnActorThatCannotExistIsNotFound(string $actor): void
    {
        self::assertSame(404, $this->put($this->app(), $actor, 'x')->getStatusCode());
        self::assertSame([], $this->sidecar->requests);
    }

    /** Otherwise, both would write into each other's state. */
    public function testAFactoryThatReturnsAnActorInUseIsRefusedUntilItsDeactivation(): void
    {
        $app = $this->app(new HostedReusingFactory(new ConstructorObjectFactory()));
        $this->put($app, 'A/1', 'a');

        self::assertSame(404, $this->put($app, 'B/2', 'b')->getStatusCode());
        self::assertSame(200, $this->put($app, 'A/1', 'a2')->getStatusCode());
        self::assertSame(['A/1' => 'a2'], $this->saved());

        $this->deactivate($app, 'A/1');
        self::assertSame(200, $this->put($app, 'B/2', 'b')->getStatusCode());
        self::assertSame(['A/1' => 'goodbye', 'B/2' => 'b'], $this->saved());
    }

    public function testTimersBelongToTheActorThatCreatesThemAlsoWhenTheFactoryClones(): void
    {
        $app = $this->app(new HostedReusingFactory(new ConstructorObjectFactory(), cloning: true));
        foreach (['A/007', 'B/2', 'A/007'] as $actor) {
            $this->sidecar->respond('POST', "/v1.0/actors/{$actor}/timers/tick", null);
            self::assertSame(200, $this->call($app, $actor, 'startTimer', 'tick')->getStatusCode());
        }

        self::assertSame(
            ['/v1.0/actors/A/007/timers/tick', '/v1.0/actors/B/2/timers/tick', '/v1.0/actors/A/007/timers/tick'],
            array_column($this->sidecar->requests, 'path'),
        );
    }

    public function testAnActorCanCreateATimerWhileItIsActivated(): void
    {
        LifecycleActor::$onActivation = static fn(LifecycleActor $actor) => $actor->startTimer('tick');
        $this->sidecar->respond('POST', '/v1.0/actors/A/007/timers/tick', null);

        self::assertSame(200, $this->put($this->app(), 'A/007', 'a')->getStatusCode());
        self::assertSame(['A/007' => 'a'], $this->saved());
        self::assertContains('/v1.0/actors/A/007/timers/tick', array_column($this->sidecar->requests, 'path'));
    }

    public function testNullReachesAParameterThatHasNoDefault(): void
    {
        self::assertSame(200, $this->put($this->app(), 'A/1', null)->getStatusCode());
        self::assertSame(['A/1' => 'nothing'], $this->saved());
    }

    private function app(?ObjectFactory $factory = null, LoggerInterface $logger = new NullLogger()): DaprAppHandler
    {
        $builder = new DaprAppBuilder()
            ->daprClient($this->sidecar->client())
            ->logger($logger)
            ->actors(new ActorConfig([
                'A' => LifecycleActor::class,
                'B' => LifecycleActor::class,
                'Broken' => ActorWithoutItsDependency::class,
            ], keepActive: true));

        return ($factory === null ? $builder : $builder->objectFactory($factory))->build();
    }

    private function put(DaprAppHandler $app, string $actor, ?string $value): ResponseInterface
    {
        return $this->call($app, $actor, 'put', $value);
    }

    private function call(DaprAppHandler $app, string $actor, string $method, ?string $argument): ResponseInterface
    {
        return $app->handle(new ServerRequest('PUT', "/actors/{$actor}/method/{$method}", [], json_encode($argument)));
    }

    private function deactivate(DaprAppHandler $app, string $actor): ResponseInterface
    {
        return $app->handle(new ServerRequest('DELETE', "/actors/{$actor}"));
    }

    /** @return array<string, string> the value that was saved last, by actor */
    private function saved(): array
    {
        $saved = [];
        foreach ($this->sidecar->requests as $request) {
            if (
                $request->method === 'POST'
                && preg_match('~^/v1\.0/actors/(.+)/state$~', $request->path, $actor) === 1
            ) {
                $saved[$actor[1]] = $request->json()[0]['request']['value'];
            }
        }

        return $saved;
    }
}
