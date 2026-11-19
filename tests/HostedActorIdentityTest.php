<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorState;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Cache\FileCache;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\ObjectFactory;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\AppCallback\AppCallbacks;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\ObjectFactoryHandlerResolver;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\Mocks\MockedHttpClientContainer;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/DaprTests.php';

final class HostedAliasState extends ActorState
{
    public ?string $value = null;
}

/** Clears an actor's entries only after the Fiber that asked was resumed, as a cache on a remote store may. */
final class HostedSuspendingFileCache extends FileCache
{
    /** How many times an actor's entries were cleared. */
    public static int $clears = 0;

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void
    {
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }
        parent::clearActor($daprType, $actorId);
        ++self::$clears;
    }
}

/** A host's own configuration, whose lookup fails once `$failure` is set, as one backed by a remote store may. */
final class HostedFailingConfig extends ActorConfig
{
    public ?RuntimeException $failure = null;

    #[\Override]
    public function getActorClass(string $daprType): ?string
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return parent::getActorClass($daprType);
    }
}

/** A file cache whose next `clearActor()` fails, and whose next `reset()` waits until its Fiber is resumed. */
final class HostedFaultyFileCache extends FileCache
{
    public static bool $failNextClear = false;
    public static bool $suspendNextReset = false;

    /** How many times clearing an actor's entries was attempted, failed or not. */
    public static int $clearAttempts = 0;

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void
    {
        ++self::$clearAttempts;
        if (self::$failNextClear) {
            self::$failNextClear = false;
            throw new RuntimeException('the cache store is unavailable');
        }
        parent::clearActor($daprType, $actorId);
    }

    #[\Override]
    public function reset(): void
    {
        if (self::$suspendNextReset && Fiber::getCurrent() !== null) {
            self::$suspendNextReset = false;
            Fiber::suspend();
        }
        parent::reset();
    }
}

/** A logger that runs a scripted action at its next record of a level, as one that ships records to a store may. */
final class HostedScriptedLogger extends \Psr\Log\AbstractLogger
{
    /** @var array<string, Closure> Runs once, at the next record of its level */
    public array $next = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $action = $this->next[$level] ?? null;
        unset($this->next[$level]);
        if ($action !== null) {
            $action();
        }
    }
}

/** One class registered under several Dapr types, among them, in some tests, the type it declares. */
final class HostedAliasActor extends AbstractActor
{
    public static bool $timerOnActivation = false;
    public static bool $writeOnDeactivation = false;
    public static int $activations = 0;
    public static int $deactivations = 0;

    /** Runs inside `onActivation()` with the instance, as a call to the sidecar or to another actor would. */
    public static ?Closure $whileActivating = null;

    /** Runs inside `onDeactivation()`, as an actor call that reenters the runtime would. */
    public static ?Closure $whileDeactivating = null;

    /** Runs between the two timers of `timers()`, as a reentrant call to another actor would. */
    public static ?Closure $betweenTimers = null;

    /** Runs inside `getType()`, as an actor that looks its type up may. */
    public static ?Closure $whileNaming = null;

    public function __construct(
        string $id,
        private HostedAliasState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        if (self::$whileNaming !== null) {
            (self::$whileNaming)();
        }

        return 'HostedDeclared';
    }

    #[\Override]
    public function onActivation(): void
    {
        ++self::$activations;
        if (self::$timerOnActivation) {
            $this->createTimer(new Timer('tick', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
        }
        if (self::$whileActivating !== null) {
            (self::$whileActivating)($this);
        }
    }

    #[\Override]
    public function onDeactivation(): void
    {
        ++self::$deactivations;
        if (self::$writeOnDeactivation) {
            $this->state->value = 'goodbye';
        }
        if (self::$whileDeactivating !== null) {
            (self::$whileDeactivating)();
        }
    }

    public function put(string $value): void
    {
        $this->state->value = $value;
    }

    /** Creates the timer `before`, runs the reentrant call, if any, then creates the timer `after`. */
    public function timers(): void
    {
        $this->createTimer(new Timer('before', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
        $nested = self::$betweenTimers;
        self::$betweenTimers = null;
        if ($nested !== null) {
            $nested();
        }
        $this->createTimer(new Timer('after', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
    }
}

/** Normalizes the id it is given, as an actor with a numeric id may: `getId()` answers 7 for the inbound id `007`. */
final class HostedNumericActor extends AbstractActor
{
    private static int $instances = 0;

    private int $instance;

    public function __construct(
        string $id,
        private HostedAliasState $state,
    ) {
        parent::__construct($id);
        $this->instance = ++self::$instances;
    }

    #[\Override]
    public function getType(): string
    {
        return 'Numbered';
    }

    #[\Override]
    public function getId(): mixed
    {
        return (int) $this->id;
    }

    /** @var list<string> The id each activation addressed, as its helpers see it in `onActivation()` */
    public static array $activatedIds = [];

    #[\Override]
    public function onActivation(): void
    {
        self::$activatedIds[] = $this->getActorReference()->getActorId();
    }

    /** @var list<string> The id each deactivation addressed, as its helpers see it in `onDeactivation()` */
    public static array $deactivatedIds = [];

    #[\Override]
    public function onDeactivation(): void
    {
        self::$deactivatedIds[] = $this->getActorReference()->getActorId();
    }

    public function put(string $value): void
    {
        $this->state->value = $value;
    }

    /** Which instance answered, so a test can tell a retained activation from a recreated one. */
    public function instance(): int
    {
        return $this->instance;
    }

    /** Runs inside a turn, as a reentrant call back into the app would. */
    public static ?Closure $inTurn = null;

    public function reenter(): void
    {
        if (self::$inTurn !== null) {
            (self::$inTurn)();
        }
    }
}

/** A runtime a host subclassed to observe deactivations: the deactivate callback still goes through its override. */
final class HostedRecordingRuntime extends ActorRuntime
{
    /** @var list<array{string, ?string}> The id each instance reports and the type the override was given */
    public array $deactivations = [];

    /** Runs before the override calls the base implementation, as an override that waits on a Fiber would. */
    public ?Closure $beforeDeactivating = null;

    /** Runs once, with the reference, before the next `resolveActor()` calls the base, as an override that works would. */
    public ?Closure $beforeResolving = null;

    #[\Override]
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $before = $this->beforeResolving;
        $this->beforeResolving = null;
        if ($before !== null) {
            $before($reference);
        }

        return parent::resolveActor($reference, $loan);
    }

    #[\Override]
    public function deactivateActor(Actor $actor, ?string $actorType = null): void
    {
        if ($this->beforeDeactivating !== null) {
            ($this->beforeDeactivating)();
        }
        $this->deactivations[] = [(string) $actor->getId(), $actorType];
        parent::deactivateActor($actor, $actorType);
    }
}

/**
 * Hands out one instance per class, as a container that shares its actor service would, or, when cloning, a clone of
 * the first instance it built, as a container that keeps a prototype would.
 */
final class HostedReusingFactory implements ObjectFactory
{
    /** @var array<string, object> */
    private array $instances = [];

    public function __construct(
        private readonly ObjectFactory $inner,
        private readonly bool $cloning = false,
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        if (!is_subclass_of($class, Actor::class)) {
            return $this->inner->make($class, $parameters);
        }

        if ($this->cloning && isset($this->instances[$class])) {
            return clone $this->instances[$class];
        }

        return $this->instances[$class] ??= $this->inner->make($class, $parameters);
    }
}

/**
 * Uses `ActorTrait` but declares its own `init()`, keeping the trait's method under another name. Its setup is its own
 * or its factory's business: the hosted runtime calls neither method.
 */
final class HostedOverriddenInitActor implements Actor
{
    use ActorTrait {
        init as private sdkInit;
    }

    public static int $inits = 0;

    public function __construct(
        private string $id,
    ) {}

    public function init(mixed ...$anything): void
    {
        ++self::$inits;
    }

    #[\Override]
    public function getType(): string
    {
        return 'HostedOverriddenInit';
    }

    #[\Override]
    public function getId(): mixed
    {
        return $this->id;
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void {}

    #[\Override]
    public function onActivation(): void {}

    #[\Override]
    public function onDeactivation(): void {}

    public function helpersBound(): bool
    {
        return isset($this->actorHandler) || isset($this->reference);
    }
}

/** Builds actors like a container whose factory hands them its own `ActorHandler` and a reference of its choosing. */
final readonly class HostedBindingFactory implements ObjectFactory
{
    public function __construct(
        private ObjectFactory $inner,
        private ActorHandler $handler,
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        $object = $this->inner->make($class, $parameters);
        if ($object instanceof HostedAliasActor) {
            $object->init($this->handler, new ActorReference('factory-id', 'FactoryType'));
        }

        return $object;
    }
}

/** Implements `Actor` itself, with the SDK's helpers from `ActorTrait`, as the actor guide allows. */
final class HostedTraitActor implements Actor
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

/** A custom `Actor` without `ActorTrait` whose own `init()` has nothing to do with the SDK's helpers. */
final class HostedOwnInitActor implements Actor
{
    public static int $inits = 0;

    public function __construct(
        private string $id,
    ) {}

    public function init(mixed ...$anything): void
    {
        ++self::$inits;
    }

    #[\Override]
    public function getType(): string
    {
        return 'HostedOwnInit';
    }

    #[\Override]
    public function getId(): mixed
    {
        return $this->id;
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void {}

    #[\Override]
    public function onActivation(): void {}

    #[\Override]
    public function onDeactivation(): void {}

    #[\Override]
    public function deleteTimer(string $name): bool
    {
        return false;
    }

    #[\Override]
    public function createTimer(Timer $timer): bool
    {
        return false;
    }

    #[\Override]
    public function deleteReminder(string $name): bool
    {
        return false;
    }

    #[\Override]
    public function getReminder(string $name): ?Reminder
    {
        return null;
    }

    #[\Override]
    public function createReminder(Reminder $reminder): bool
    {
        return false;
    }

    public function ping(): string
    {
        return 'pong';
    }
}

/**
 * The identity the sidecar addresses an actor by (its registered type, not the type the class declares) carries
 * through activation, the SDK's timer and reminder helpers, state and the cache cleared on deactivation.
 */
final class HostedActorIdentityTest extends DaprTests
{
    /** @var list<string> */
    private array $cacheDirectories = [];

    private string $id;

    /** Two ids that one actor class normalizes to the same `getId()`: `00{n}` and `{n}`. */
    private string $paddedId;
    private string $plainId;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();
        HostedAliasActor::$timerOnActivation = false;
        HostedAliasActor::$writeOnDeactivation = false;
        HostedAliasActor::$activations = 0;
        HostedAliasActor::$deactivations = 0;
        HostedNumericActor::$activatedIds = [];
        HostedNumericActor::$deactivatedIds = [];
        HostedOwnInitActor::$inits = 0;
        HostedOverriddenInitActor::$inits = 0;
        HostedAliasActor::$whileActivating = null;
        HostedAliasActor::$whileDeactivating = null;
        HostedAliasActor::$betweenTimers = null;
        HostedAliasActor::$whileNaming = null;
        HostedFaultyFileCache::$failNextClear = false;
        HostedFaultyFileCache::$suspendNextReset = false;
        HostedFaultyFileCache::$clearAttempts = 0;
        HostedSuspendingFileCache::$clears = 0;
        HostedNumericActor::$inTurn = null;
        // Every test owns its actor ids, so the file cache entries it creates and removes are its own. They are all
        // registered for removal here, before any turn can fail.
        $this->id = 'hosted-' . bin2hex(random_bytes(6));
        $this->plainId = (string) random_int(100_000_000, 999_999_999);
        $this->paddedId = '00' . $this->plainId;
        foreach (['AliasA', 'AliasB', 'HostedDeclared'] as $type) {
            $this->cacheDirectories[] = $this->cacheDirectory($type, $this->id);
        }
        foreach ([$this->paddedId, $this->plainId] as $id) {
            $this->cacheDirectories[] = $this->cacheDirectory('Numbered', $id);
        }
    }

    #[\Override]
    public function tearDown(): void
    {
        foreach ($this->cacheDirectories as $directory) {
            foreach (glob($directory . '/*.actor') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
        parent::tearDown();
    }

    public function testTheDeactivateCallbackClearsOnlyTheCacheOfTheAddressedAlias(): void
    {
        HostedAliasActor::$writeOnDeactivation = true;
        $stack = $this->getHttpClientStack([new Response(204), new Response(204), new Response(204)]);
        $handler = $this->handler($stack, FileCache::class);
        $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        $this->call($handler, 'PUT', "/actors/AliasB/{$this->id}/method/put", '"b"');
        self::assertNotSame([], $this->cacheFiles('AliasA'));
        self::assertNotSame([], $this->cacheFiles('AliasB'));

        $response = $this->call($handler, 'DELETE', "/actors/AliasA/{$this->id}");

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(3, $stack->history);
        $commit = $stack->history[2]['request'];
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $commit);
        $this->assertRequestBody('[{"operation":"upsert","request":{"key":"value","value":"goodbye"}}]', $commit);
        self::assertSame([], $this->cacheFiles('AliasA'), 'the deactivated alias left no cache behind');
        self::assertNotSame([], $this->cacheFiles('AliasB'), 'the other alias keeps its cache');
        self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));
    }

    public function testDeactivationOutsideATurnClearsOnlyTheCacheOfTheNamedAlias(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack);
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        $actor = $runtime->resolveActor($a, fn($actor) => $actor);
        $runtime->resolveActor($a, fn($actor) => $runtime->doMethod($actor, 'put', 'a'));
        $runtime->resolveActor($b, fn($actor) => $runtime->doMethod($actor, 'put', 'b'));
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'the alias to deactivate has a cache');

        $runtime->deactivateActor($actor, 'AliasA');

        self::assertSame([], $this->cacheFiles('AliasA'));
        self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));
    }

    /**
     * The class declares `HostedDeclared` and is also registered under it. Deactivating the `AliasA` instance without
     * naming a type must not reach the `HostedDeclared` activation with the same id, nor must naming that type.
     *
     * @return iterable<string, array{?string}>
     */
    public static function typeArguments(): iterable
    {
        yield 'without a type' => [null];
        yield 'with the alias it was activated under' => ['AliasA'];
        yield 'with the type of another live activation' => ['HostedDeclared'];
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
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'));

        $runtime->deactivateActor($aliasActor, $actorType);

        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('AliasA'), 'the deactivated alias left no cache behind');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertSame($declaredActor, $runtime->resolveActor($declared, fn($actor) => $actor), 'still active');
        self::assertNotSame($aliasActor, $runtime->resolveActor($alias, fn($actor) => $actor), 'activated afresh');
    }

    /** @return iterable<string, array{bool}> */
    public static function deactivationEntryPoints(): iterable
    {
        yield 'deactivateActor() with the type' => [false];
        yield 'deactivateAddressed() with the reference' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deactivationEntryPoints')]
    public function testAnUnownedInstanceDoesNotDeactivateTheLiveActivationItsIdentityCollidesWith(bool $addressed): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $live = $this->put($runtime, $reference, 'a');
        // Same class, alias and id, built by another runtime: this one does not hold it.
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);

        if ($addressed) {
            $runtime->deactivateAddressed($reference, $stranger);
        } else {
            $runtime->deactivateActor($stranger, 'AliasA');
        }

        self::assertSame(1, HostedAliasActor::$deactivations, 'the stranger was told to deactivate');
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'the live activation keeps its cache');
        self::assertSame($live, $runtime->resolveActor($reference, fn($actor) => $actor), 'and stays active');
    }

    public function testAnUnownedInstanceWithoutATypeHasTheCacheOfItsDeclaredTypeCleared(): void
    {
        $actors = ['HostedDeclared' => HostedAliasActor::class];
        $declared = new ActorReference($this->id, 'HostedDeclared');
        $stranger = $this->put($this->runtime($this->getHttpClientStack([new Response(204)]), $actors), $declared, 'd');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'));

        $this->runtime($this->getHttpClientStack([]), $actors)->deactivateActor($stranger);

        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('HostedDeclared'));
    }

    public function testTheDeactivateCallbackRoutesByTheInboundIdNotTheIdTheActorNormalizes(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->handler($stack, FileCache::class, ['Numbered' => HostedNumericActor::class]);
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->paddedId}/method/put", '"padded"');
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->plainId}/method/put", '"plain"');
        $padded = $this->instance($handler, $this->paddedId);
        $plain = $this->instance($handler, $this->plainId);
        self::assertSame(['value' => 'padded'], $this->cachedState('Numbered', $this->paddedId));

        $response = $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->cacheFiles('Numbered', $this->paddedId), 'the addressed actor left no cache');
        self::assertSame(['value' => 'plain'], $this->cachedState('Numbered', $this->plainId), 'the other id kept its');
        self::assertSame($plain, $this->instance($handler, $this->plainId), 'the other id stays active');
        self::assertNotSame(
            $padded,
            $this->instance($handler, $this->paddedId),
            'the addressed id is activated afresh',
        );
    }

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
        self::assertCount(1, $custom->history, 'the timer went through the handler the factory bound');
        $this->assertRequestMethod('POST', $custom->history[0]['request']);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/timers/tick", $custom->history[0]['request']);
        self::assertCount(1, $host->history, 'the host handler only committed the state');
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $host->history[0]['request']);
    }

    /** @return iterable<string, array{bool}> */
    public static function deactivateCallbacks(): iterable
    {
        yield 'in a turn of its own' => [false];
        yield 'inside a turn on the same actor' => [true];
    }

    /**
     * A host that subclasses `ActorRuntime` sees the callback in its `deactivateActor()` override, and the base
     * implementation still acts on the id the sidecar addressed (`00{n}`), not the one the actor reports (`{n}`).
     */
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
        self::assertSame([[$this->plainId, 'Numbered']], $runtime->deactivations, 'the override was called');
        self::assertSame([], $this->cacheFiles('Numbered', $this->paddedId), 'the addressed actor left no cache');
        self::assertSame(['value' => 'plain'], $this->cachedState('Numbered', $this->plainId), 'the other id kept its');
        self::assertSame($plain, $this->instance($handler, $this->plainId), 'the other id stays active');
        self::assertNotSame($padded, $this->instance($handler, $this->paddedId), 'the addressed id starts afresh');
    }

    /**
     * The factory hands one instance to `00{n}` and `{n}`, so the instance alone cannot tell which activation the
     * sidecar deactivates: the base `deactivateActor()` must act on the id the callback addressed.
     */
    public function testAnOverriddenDeactivateActorDeactivatesTheAddressedIdOfAnInstanceTheFactoryReuses(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime, $handler] = $this->recordingHost($stack, ['Numbered' => HostedNumericActor::class], true);
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->paddedId}/method/put", '"padded"');
        $shared = $this->instance($handler, $this->paddedId);
        self::assertSame($shared, $this->instance($handler, $this->plainId), 'both ids share the instance');
        self::assertSame(['value' => 'padded'], $this->cachedState('Numbered', $this->paddedId));

        $response = $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([[$this->plainId, 'Numbered']], $runtime->deactivations, 'the override was called');
        self::assertSame([], $this->cacheFiles('Numbered', $this->paddedId), 'the addressed id left no cache');
    }

    /**
     * Nothing is active under the stranger's identity when its deactivation begins, but its `onDeactivation()`
     * activates an actor there. That activation and the cache it wrote outlive the stranger's deactivation.
     */
    public function testAnActivationThatAnUnownedInstanceStartsWhileDeactivatingIsKept(): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([new Response(204)]));
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $fresh = null;
        HostedAliasActor::$whileDeactivating = function () use ($runtime, $reference, &$fresh): void {
            HostedAliasActor::$whileDeactivating = null;
            $fresh = $this->put($runtime, $reference, 'fresh');
        };

        $runtime->deactivateActor($stranger, 'AliasA');

        self::assertInstanceOf(HostedAliasActor::class, $fresh);
        self::assertNotSame($stranger, $fresh);
        self::assertSame(['value' => 'fresh'], $this->cachedState('AliasA'), 'the new activation keeps its cache');
        self::assertSame($fresh, $runtime->resolveActor($reference, fn($actor) => $actor), 'and stays active');
    }

    /**
     * As above, but the factory hands the instance being deactivated to the activation its `onDeactivation()` starts.
     * That activation is new even though its instance is not, so it stays.
     */
    public function testAnActivationOfTheSameInstanceThatItsOwnDeactivationStartsIsKept(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        [$runtime] = $this->recordingHost($stack, ['AliasA' => HostedAliasActor::class], reuseInstances: true);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        $runtime->deactivateActor($actor);
        self::assertSame([], $this->cacheFiles('AliasA'), 'the instance is no longer held, and its cache is gone');
        HostedAliasActor::$whileDeactivating = function () use ($runtime, $reference, $actor): void {
            HostedAliasActor::$whileDeactivating = null;
            self::assertSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor), 'the factory reuses it');
            // The reused instance writes into the state of its first activation, so the new one's cache is written
            // here, as its own flush would write it.
            $this->writeCache($reference, 'fresh');
        };

        $runtime->deactivateActor($actor, 'AliasA');

        self::assertSame(2, HostedAliasActor::$activations, 'onDeactivation() activated it again');
        self::assertSame(['value' => 'fresh'], $this->cachedState('AliasA'), 'the new activation keeps its cache');
        self::assertSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor));
        self::assertSame(2, HostedAliasActor::$activations, 'that activation is still the live one');
    }

    /**
     * The factory hands one instance to `00{n}` and `{n}`, and the host's `deactivateActor()` override waits on a Fiber
     * before it calls the base implementation. Each deactivate callback still deactivates the id it addressed, not the
     * one whose callback began last.
     */
    public function testOverlappingDeactivateCallbacksOnAReusedInstanceEachDeactivateTheIdTheyAddressed(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        [$runtime, $handler] = $this->recordingHost($stack, ['Numbered' => HostedNumericActor::class], true);
        $this->call($handler, 'PUT', "/actors/Numbered/{$this->paddedId}/method/put", '"padded"');
        $this->instance($handler, $this->plainId);
        self::assertSame([$this->paddedId, $this->plainId], HostedNumericActor::$activatedIds, 'both ids are active');
        self::assertSame(['value' => 'padded'], $this->cachedState('Numbered', $this->paddedId));

        $runtime->beforeDeactivating = static fn() => Fiber::suspend();
        $padded = new Fiber(fn() => $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}"));
        $plain = new Fiber(fn() => $this->call($handler, 'DELETE', "/actors/Numbered/{$this->plainId}"));
        try {
            $padded->start();
            $plain->start();
            $padded->resume();
            self::assertSame(200, $padded->getReturn()->getStatusCode(), (string) $padded->getReturn()->getBody());
            self::assertSame(
                [],
                $this->cacheFiles('Numbered', $this->paddedId),
                'the leading-zero id left no cache once its own callback ended',
            );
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
            'both ids were deactivated and start afresh',
        );
    }

    /**
     * The factory hands one instance to `00{n}` and `{n}`. While the deactivate callback of `00{n}` runs, the host's
     * `deactivateActor()` override makes a reentrant call that deactivates the instance from a turn on `{n}`. That call
     * deactivates `{n}`, the activation of its own turn, and the callback still deactivates `00{n}` once it has.
     */
    public function testADeactivationInATurnThatTheDeactivateCallbackNestsDeactivatesTheActivationOfThatTurn(): void
    {
        $stack = $this->getHttpClientStack([]);
        [$runtime, $handler] = $this->recordingHost($stack, ['Numbered' => HostedNumericActor::class], true);
        $padded = new ActorReference($this->paddedId, 'Numbered');
        $plain = new ActorReference($this->plainId, 'Numbered');
        // The reused instance writes into the state of its first activation, so each id's cache is written here.
        $this->writeCache($padded, 'padded');
        $this->writeCache($plain, 'plain');
        $this->instance($handler, $this->paddedId);
        $this->instance($handler, $this->plainId);
        self::assertSame([$this->paddedId, $this->plainId], HostedNumericActor::$activatedIds, 'both ids are active');
        $afterNestedTurn = null;
        $runtime->beforeDeactivating = function () use ($runtime, $plain, &$afterNestedTurn): void {
            $runtime->beforeDeactivating = null;
            $runtime->resolveActor($plain, static fn(Actor $actor) => $runtime->deactivateActor($actor));
            $afterNestedTurn = [
                'deactivated' => HostedNumericActor::$deactivatedIds,
                'plain cache' => $this->cacheFiles('Numbered', $this->plainId),
                'padded cache' => $this->cachedState('Numbered', $this->paddedId),
            ];
        };

        $response = $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            ['deactivated' => [$this->plainId], 'plain cache' => [], 'padded cache' => ['value' => 'padded']],
            $afterNestedTurn,
            'once the nested turn ended, its own id was deactivated and the addressed one not yet',
        );
        self::assertSame(
            [[$this->plainId, null], [$this->plainId, 'Numbered']],
            $runtime->deactivations,
            'the override saw the nested call, then the callback',
        );
        self::assertSame([$this->plainId, $this->paddedId], HostedNumericActor::$deactivatedIds);
        self::assertSame([], $this->cacheFiles('Numbered', $this->paddedId), 'the addressed id left no cache');
        $this->instance($handler, $this->paddedId);
        $this->instance($handler, $this->plainId);
        self::assertSame(
            [$this->paddedId, $this->plainId, $this->paddedId, $this->plainId],
            HostedNumericActor::$activatedIds,
            'both ids were deactivated and start afresh',
        );
    }

    /**
     * `deactivateActor()` finds `AliasA` idle, and its `onDeactivation()` waits on a Fiber. Meanwhile a turn on that
     * activation begins in another Fiber, writes and waits. The deactivation neither drops the activation nor clears
     * its cache under the running turn: both happen once that turn committed, and the hook does not run again.
     */
    public function testAnActivationThatATurnEntersWhileItsDeactivationWaitsIsDeactivatedAfterThatTurnCommits(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $deactivation = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $turn = new Fiber(static fn(): mixed => $runtime->resolveActor(
            $reference,
            static function (Actor $actor) use ($runtime): Actor {
                $runtime->doMethod($actor, 'put', 'b');
                Fiber::suspend();

                return $actor;
            },
        ));

        $deactivation->start();
        $turn->start();
        $deactivation->resume();

        self::assertTrue($deactivation->isTerminated());
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'the cache stays while the turn runs');
        self::assertCount(1, $stack->history, 'the turn has not committed');

        $turn->resume();

        self::assertSame($actor, $turn->getReturn(), 'the turn ran on the activation being deactivated');
        self::assertCount(2, $stack->history);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $stack->history[1]['request']);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"b"}}]',
            $stack->history[1]['request'],
        );
        self::assertSame([], $this->cacheFiles('AliasA'), 'the cache is cleared after the commit');
        self::assertSame(1, HostedAliasActor::$deactivations, 'the hook ran once');
        self::assertNotSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor), 'activated afresh');
    }

    /**
     * 011-R15. `deactivateActor()` finds `AliasA` idle and its hook waits. Turn B begins and writes, the hook returns and
     * requests the deactivation, and B's outermost commit waits on the sidecar. Turn C on `AliasA` arrives then. Its
     * write would be wiped when B's commit resets the shared states and the activation is dropped, so C is refused
     * before it runs. Its retry after B ended sends its write on a fresh activation.
     */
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
        $turnB = new Fiber(static fn(): mixed => $runtime->resolveActor(
            $reference,
            static function (Actor $actor) use ($runtime): void {
                $runtime->doMethod($actor, 'put', 'b');
                Fiber::suspend();
            },
        ));

        $deactivation->start();
        $turnB->start();
        $deactivation->resume();
        $turnB->resume();
        self::assertFalse($turnB->isTerminated(), 'turn B waits for the sidecar to accept its commit');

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
        self::assertSame([], $this->cacheFiles('AliasA'), 'turn B committed, then the activation was dropped');
        self::assertSame(['value' => 'other'], $this->cachedState('AliasB'), 'another key was not refused');

        self::assertNotSame($actor, $this->put($runtime, $reference, 'c'), 'the retry activates afresh');
        self::assertSame(3, HostedAliasActor::$activations, 'AliasA twice, AliasB once');
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertCount(4, $stack->history);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $stack->history[3]['request']);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"c"}}]',
            $stack->history[3]['request'],
        );
    }

    /**
     * 011-R15. Any outermost commit resets the shared states once the sidecar accepted it, so a turn that arrives while
     * it waits is refused, whether the commit succeeds or fails. Afterwards the key admits turns again: after a
     * success on the same activation, after a failure on a fresh one.
     */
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
        } catch (\Dapr\Exceptions\SaveStateFailure $failure) {
        }

        $this->assertTurnCWasRefused($turnC, $reference, $stack);
        self::assertCount(2, $stack->history);
        self::assertSame($commitStatus !== 204, $failure !== null, 'turn B fails exactly when its commit fails');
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
        } catch (\Dapr\Exceptions\Http\ActorBusy $busy) {
            $refusal = $busy;
        } finally {
            $turn->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame($reference, $refusal->reference);
        self::assertSame(0, HostedAliasActor::$deactivations);
        self::assertSame(['value' => 'b'], $this->cachedState('AliasA'));
        $runtime->deactivateActor($actor);
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('AliasA'));
    }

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

    /** 011-R15 through the callback: the refused turn answers a retryable `503`, and its retry answers `200`. */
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
        self::assertCount(1, $stack->history, 'the refused turn sent nothing');

        self::assertSame(200, $this->call($handler, 'PUT', $path, '"c"')->getStatusCode());
        self::assertCount(2, $stack->history);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"c"}}]',
            $stack->history[1]['request'],
        );
        self::assertSame(1, HostedAliasActor::$activations, 'the retry ran on the same activation');
    }

    /**
     * 011-R17. A direct deactivation finds `AliasA` idle and its hook waits. The deactivate callback deactivates the same
     * activation meanwhile, and its cache clearing waits. The direct deactivation then leaves the cleanup to the
     * callback: the key stays refused until that one clearing ended, and a replacement activated afterwards keeps its
     * cache.
     */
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
        $callback = new Fiber(static fn(): mixed => $runtime->resolveActor(
            $reference,
            static fn(Actor $actor) => $runtime->deactivateAddressed($reference, $actor),
        ));

        $direct->start();
        $callback->start();
        $direct->resume();
        $whileClearing = $this->refusal(fn(): Actor => $this->put($runtime, $reference, 'early'));
        $callback->resume();
        $replacement = $this->put($runtime, $reference, 'r');
        if (!$direct->isTerminated()) {
            $direct->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $whileClearing);
        self::assertTrue($callback->isTerminated());
        self::assertNotSame($actor, $replacement);
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the replacement keeps its cache');
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor), 'and stays active');
    }

    /**
     * 011-R17. A turn writes `b`, deactivates `AliasA` and commits, then clearing the cache fails. The commit stands: the
     * failure is reported, but the states are not rolled back and the activation is not discarded a second time. A
     * replacement activated once the failure was reported keeps its activation and its cache.
     */
    public function testAnEvictionThatFailsAfterTheCommitLeavesTheReplacementAlone(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedFaultyFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedFaultyFileCache::$failNextClear = true;
        HostedFaultyFileCache::$suspendNextReset = true;
        $turn = new Fiber(static fn(): mixed => $runtime->resolveActor(
            $reference,
            static function (Actor $actor) use ($runtime): void {
                $runtime->doMethod($actor, 'put', 'b');
                $runtime->deactivateActor($actor);
            },
        ));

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

    /**
     * 011-R20. A direct deactivation finds `AliasA` idle and its hook waits. A turn writes `b`, and its outermost commit
     * waits on the sidecar when the hook returns. The deactivation is still requested: once that commit ended, the
     * activation is dropped and its cache cleared.
     */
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
        $deactivation->resume();
        self::assertTrue($deactivation->isTerminated());
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'the commit has not ended');
        $turn->resume();

        self::assertSame($actor, $turn->getReturn());
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"b"}}]',
            $stack->history[1]['request'],
        );
        self::assertSame([], $this->cacheFiles('AliasA'), 'cleared after the commit');
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertNotSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor), 'activated afresh');
    }

    /**
     * 011-R17 for an instance the runtime does not hold. Two such deactivations of the vacant `AliasA` wait in their
     * hooks, then the first clears the cache and waits. The second leaves the clearing to the first, so a replacement
     * activated once it ended keeps its cache.
     */
    public function testOnlyOneOfTwoDeactivationsOfAnUnheldInstanceClearsTheCache(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedSuspendingFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        HostedAliasActor::$whileDeactivating = static fn() => Fiber::suspend();
        $first = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        $second = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));

        $first->start();
        $second->start();
        $first->resume();
        $second->resume();
        $first->resume();
        HostedAliasActor::$whileDeactivating = null;
        $replacement = $this->put($runtime, $reference, 'r');
        if (!$second->isTerminated()) {
            $second->resume();
        }

        self::assertTrue($first->isTerminated());
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the replacement keeps its cache');
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor));
    }

    /** 011-R19. Clearing the cache after the deactivate callback committed fails: the callback fails, it is not busy. */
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

    /**
     * 011-R18. A deactivation dropped `AliasA` and waits while its cache is cleared. A direct deactivation of the same
     * instance meanwhile still finds the activation it retires, under the alias: it is refused, the hook does not run
     * again, and the cache of the type the class declares is not touched.
     */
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

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame('AliasA', $refusal->reference->getActorType());
        self::assertSame(1, HostedAliasActor::$deactivations, 'the hook did not run again');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertSame([], $this->cacheFiles('AliasA'));
    }

    /**
     * 011-R19. Only a callback refused before its actor ran answers `503`. `AliasA` creates a timer, then calls
     * `AliasB`, which commits in another Fiber, and does not handle that refusal. The timer exists, so repeating the
     * call is not safe: the callback fails like any failing turn.
     */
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

    /** 011-R19. A busy call that `onActivation()` makes fails the activation, which answers `404` as before. */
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

    /**
     * 011-R21. `onActivation()` of `AliasA` waits on a Fiber, as a timer it creates through a remote sidecar would. A
     * turn on the same key that arrives meanwhile is refused instead of activating a second instance, and its retry
     * runs on the activation that finished.
     */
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

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame(1, HostedAliasActor::$activations);
        self::assertSame($first->getReturn(), $this->put($runtime, $reference, 'b'), 'the retry ran on that activation');
        self::assertSame(['value' => 'b'], $this->cachedState('AliasA'));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function overlappingDeactivations(): iterable
    {
        yield 'direct, its hook returns while the other clears' => [false, false];
        yield 'direct, its hook returns after the other cleared' => [false, true];
        yield 'deactivate callback, the hook returns while it clears' => [true, false];
        yield 'deactivate callback, the hook returns after it cleared' => [true, true];
    }

    /**
     * 011-R17 (fresh round 1). A direct deactivation finds `AliasA` idle, and its hook waits. Another deactivation of the
     * same activation, direct or through the deactivate callback, drops it and clears its cache meanwhile. When the
     * first hook returns, during that clearing or after it, the first deactivation leaves the key alone: the cache is
     * cleared once, and the vacant key is not taken again.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('overlappingDeactivations')]
    public function testADeactivationWhoseHookReturnsAfterAnotherClearedTheActivationLeavesTheKeyAlone(
        bool $callback,
        bool $afterClearing,
    ): void {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedSuspendingFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $stale = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $other = new Fiber(static fn(): mixed => $callback
            ? $runtime->resolveActor($reference, static fn(Actor $actor) => $runtime->deactivateAddressed(
                $reference,
                $actor,
            ))
            : $runtime->deactivateActor($actor));

        $stale->start();
        $other->start();
        self::assertFalse($other->isTerminated(), 'the other deactivation clears the cache');
        if ($afterClearing) {
            $other->resume();
            self::assertTrue($other->isTerminated());
        }
        $stale->resume();
        $staleEnded = $stale->isTerminated();
        if (!$afterClearing) {
            $other->resume();
        }
        while (!$stale->isTerminated()) {
            $stale->resume();
        }

        self::assertTrue($staleEnded, 'the first deactivation did not clear the key again');
        self::assertSame(1, HostedSuspendingFileCache::$clears);
        self::assertSame(2, HostedAliasActor::$deactivations, 'each deactivation ran the hook, as at the base');
        self::assertSame([], $this->cacheFiles('AliasA'));
        $replacement = $this->put($runtime, $reference, 'r');
        self::assertNotSame($actor, $replacement);
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
    }

    /** @return iterable<string, array{bool}> */
    public static function clearingMoments(): iterable
    {
        yield 'its hook returns while the other clears' => [false];
        yield 'its hook returns after the other cleared' => [true];
    }

    /**
     * 011-R22 (fresh round 1). Two deactivations of an instance the runtime does not hold find `AliasA` vacant, with a
     * stale cache, and wait in their hooks. The second clears the cache first. The first leaves the key alone when its
     * hook returns, during that clearing or after it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('clearingMoments')]
    public function testADeactivationOfAnUnheldInstanceLeavesTheKeyAloneOnceAnotherClearedIt(bool $afterClearing): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([new Response(
            204,
        )]), cacheClass: HostedSuspendingFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $this->writeCache($reference, 'stale');
        HostedAliasActor::$whileDeactivating = static fn() => Fiber::suspend();
        $stale = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        $other = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));

        $stale->start();
        $other->start();
        HostedAliasActor::$whileDeactivating = null;
        $other->resume();
        self::assertFalse($other->isTerminated(), 'the other deactivation clears the cache');
        if ($afterClearing) {
            $other->resume();
            self::assertTrue($other->isTerminated());
        }
        $stale->resume();
        $staleEnded = $stale->isTerminated();
        if (!$afterClearing) {
            $other->resume();
        }
        while (!$stale->isTerminated()) {
            $stale->resume();
        }

        self::assertTrue($staleEnded, 'the first deactivation did not clear the key again');
        self::assertSame(1, HostedSuspendingFileCache::$clears);
        self::assertSame([], $this->cacheFiles('AliasA'));
        self::assertNotSame($stranger, $this->put($runtime, $reference, 'r'));
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
    }

    /** @return iterable<string, array{bool}> */
    public static function activationOutcomes(): iterable
    {
        yield 'the activation succeeds' => [false];
        yield 'the activation fails' => [true];
    }

    /**
     * 011-R24. Two deactivations of an instance the runtime does not hold find `AliasA` vacant with a stale cache, and
     * their hooks wait. An activation of `AliasA` begins, and its `onActivation()` waits. The hooks return while the key
     * is being activated. A successful activation keeps the cache, as any activation started during such a hook does. A
     * failed one has it cleared once, before the key admits turns again, and still reports its own failure.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('activationOutcomes')]
    public function testADeactivationThatEndsWhileTheKeyActivatesLeavesTheCacheToThatActivation(bool $fails): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedSuspendingFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $this->writeCache($reference, 'stale');
        HostedAliasActor::$whileDeactivating = static fn() => Fiber::suspend();
        $deactivations = [
            new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA')),
            new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA')),
        ];
        foreach ($deactivations as $deactivation) {
            $deactivation->start();
        }
        HostedAliasActor::$whileDeactivating = null;
        HostedAliasActor::$whileActivating = static function () use ($fails): void {
            HostedAliasActor::$whileActivating = null;
            Fiber::suspend();
            if ($fails) {
                throw new RuntimeException('onActivation failed');
            }
        };
        $activation = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'r'));
        $activation->start();

        foreach ($deactivations as $deactivation) {
            $deactivation->resume();
            self::assertTrue($deactivation->isTerminated(), 'the deactivation leaves the key to its activation');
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
        } catch (\Dapr\Exceptions\Http\NotFound $failure) {
        }

        if (!$fails) {
            self::assertNull($failure);
            self::assertSame(0, HostedSuspendingFileCache::$clears);
            self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the activation keeps its cache');

            return;
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $failure);
        self::assertSame('onActivation failed', $failure->getPrevious()?->getMessage(), 'the root error is kept');
        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $whileClearing, 'refused while clearing');
        self::assertSame(1, HostedSuspendingFileCache::$clears, 'cleared once for both deactivations');
        self::assertSame([], $this->cacheFiles('AliasA'), 'no turn reads the stale cache');
        self::assertCount(0, $stack->history);
    }

    /**
     * 011-R18 (fresh round 1). The factory hands one instance to `AliasA` and `AliasB`, and the class declares
     * `HostedDeclared`, which has a cache of its own. While `AliasA` retires and its cache is cleared, `deactivateActor()`
     * on the instance without a type is refused as ambiguous, because both activations hold it. No other hook runs and
     * no cache is cleared. Once `AliasA` is gone, the same call deactivates `AliasB`, the instance's only holder.
     */
    public function testAnUnnamedDeactivationOfAnInstanceThatSeveralActivationsHoldIsRefused(): void
    {
        $runtime = $this->runtime(
            $this->getHttpClientStack([]),
            reuseInstances: true,
            cacheClass: HostedSuspendingFileCache::class,
        );
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        $actor = $runtime->resolveActor($a, fn($actor) => $actor);
        self::assertSame($actor, $runtime->resolveActor($b, fn($actor) => $actor), 'both aliases share the instance');
        $this->writeCache($a, 'a');
        $this->writeCache($b, 'b');
        $this->writeCache(new ActorReference($this->id, 'HostedDeclared'), 'd');
        $retiring = new Fiber(static fn() => $runtime->deactivateActor($actor, 'AliasA'));
        $retiring->start();
        self::assertFalse($retiring->isTerminated(), 'AliasA retires, and its cache is being cleared');

        $refusal = null;
        try {
            $runtime->deactivateActor($actor);
        } catch (\Dapr\Exceptions\IllegalStateTransition $refusal) {
        } finally {
            $retiring->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\IllegalStateTransition::class, $refusal);
        self::assertStringContainsString("AliasA/{$this->id}, AliasB/{$this->id}", $refusal->getMessage());
        self::assertSame(1, HostedAliasActor::$deactivations, 'no other hook ran');
        self::assertSame([], $this->cacheFiles('AliasA'));
        self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');

        $runtime->deactivateActor($actor);

        self::assertSame(2, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('AliasB'), 'the only holder left was deactivated');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'));
    }

    /** @return iterable<string, array{bool}> */
    public static function activationHosts(): iterable
    {
        yield 'through the callback, with helpers' => [true];
        yield 'through a four-argument runtime, without helpers' => [false];
    }

    /**
     * 011-R21 (fresh round 1). `onActivation()` of `AliasA` deactivates its own instance. No turn runs on it yet, but the
     * runtime knows the key it activates the instance under, which refuses the deactivation. The activation fails as
     * not found and nothing runs under `HostedDeclared`, the type the class declares: its hook and its cache stay
     * untouched. A later call activates the key normally.
     */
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
            } catch (\Dapr\Exceptions\Http\NotFound $failure) {
            }
            $busy = $failure?->getPrevious();
            self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $busy);
            self::assertSame($reference->getActorType(), $busy->reference->getActorType());
        }

        self::assertSame(0, HostedAliasActor::$deactivations, 'no hook ran');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertCount(0, $stack->history);
        $this->put($runtime, $reference, 'a');
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));
    }

    /**
     * 011-R21 (fresh round 1). The factory hands one instance to `AliasB`, which is idle, and to `AliasA`, which is
     * being activated. Inside `onActivation()`, `deactivateActor($this)` addresses `AliasA`, the activation that runs
     * there, and is refused. It does not reach `AliasB`, which keeps its activation and its cache.
     */
    public function testADeactivationThatOnActivationRequestsOnAReusedInstanceAddressesTheKeyBeingActivated(): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([]), reuseInstances: true);
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        $actor = $runtime->resolveActor($b, fn($actor) => $actor);
        $this->writeCache($b, 'b');
        $busy = null;
        HostedAliasActor::$whileActivating = static function (Actor $self) use ($runtime, &$busy): void {
            HostedAliasActor::$whileActivating = null;
            try {
                $runtime->deactivateActor($self);
            } catch (\Dapr\Exceptions\Http\ActorBusy $busy) {
                throw $busy;
            }
        };

        $failure = null;
        try {
            $runtime->resolveActor($a, fn($actor) => $actor);
        } catch (\Dapr\Exceptions\Http\NotFound $failure) {
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $failure);
        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $busy);
        self::assertSame('AliasA', $busy->reference->getActorType());
        self::assertSame(0, HostedAliasActor::$deactivations);
        self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));
        self::assertSame($actor, $runtime->resolveActor($b, fn($actor) => $actor), 'AliasB stays active');
    }

    /** @return iterable<string, array{bool}> */
    public static function instanceSharing(): iterable
    {
        yield 'an instance of its own' => [false];
        yield 'an instance that the idle AliasB holds too' => [true];
    }

    /**
     * 011-R21 (fresh round 1). `onActivation()` of `AliasA` waits on a Fiber. Meanwhile, `deactivateActor()` on its
     * instance from outside any turn does not fall back to `HostedDeclared`. An instance of its own is refused as busy
     * under `AliasA`, the key being activated. An instance that the idle `AliasB` holds too is refused as ambiguous. No
     * hook runs, no cache is cleared, and the activation then completes.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('instanceSharing')]
    public function testADeactivationOfAnInstanceWhileItIsActivatedIsRefused(bool $shared): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($stack, reuseInstances: $shared);
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        if ($shared) {
            $runtime->resolveActor($b, fn($actor) => $actor);
            $this->writeCache($b, 'b');
        }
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
        try {
            $runtime->deactivateActor($instance);
        } catch (\Dapr\Exceptions\Http\ActorBusy|\Dapr\Exceptions\IllegalStateTransition $refusal) {
        } finally {
            $activation->resume();
        }

        if ($shared) {
            self::assertInstanceOf(\Dapr\Exceptions\IllegalStateTransition::class, $refusal);
            self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));
        } else {
            self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
            self::assertSame($a, $refusal->reference);
        }
        if (!$shared) {
            // A reused instance writes into the state of its first activation, so only an own instance commits here.
            self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'once activated, the turn ran');
        }
        self::assertSame(0, HostedAliasActor::$deactivations, 'no hook ran');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertSame($instance, $activation->getReturn(), 'the activation completed');
    }

    /**
     * 011-R19 (fresh round 1). A host's `resolveActor()` override does its own work, then resolves `AliasB`, which
     * commits in another Fiber, before it passes the callback's call to the base. That `ActorBusy` is not the refusal of
     * the callback's call, and the work happened, so the callback fails with `500`, not a retryable `503`.
     */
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
            $work[] = "{$reference->getActorType()}/{$reference->getActorId()}";
            $runtime->resolveActor($other, static fn() => null);
        };

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        $turnB->resume();

        self::assertSame(["AliasA/{$this->id}"], $work, 'the override worked before the busy call');
        self::assertSame(500, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_CALLBACK_FAILED', (string) $response->getBody());
    }

    /** 011-R19. A runtime subclass that passes the call on still answers `503` when the base refuses the call itself. */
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
        self::assertSame(200, $this->call($handler, 'PUT', $path, '"b"')->getStatusCode(), 'the retry succeeds');
    }

    /**
     * 011-R25. A host's `ActorConfig` whose lookup fails makes the actor not found, as before 011, both before the first
     * activation and when an activation is reused (011-R12 validates the registration first). The turn does not run.
     */
    public function testAConfigurationLookupThatFailsIsNotFound(): void
    {
        $logger = new NullLogger();
        $config = new HostedFailingConfig(['AliasA' => HostedAliasActor::class], cacheClass: FileCache::class);
        $actorHandler = $this->getNewActorHandler($this->getHttpClientStack([])->client);
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $actorHandler,
            LoggerInterface::class => $logger,
        ]);
        $runtime = new ActorRuntime(
            $config,
            new ActorStateManager($config, $factory, $logger),
            $factory,
            $logger,
            $actorHandler,
        );
        $reference = new ActorReference($this->id, 'AliasA');
        $config->failure = new RuntimeException('the configuration store is unavailable');
        $ran = false;

        foreach ([false, true] as $active) {
            if ($active) {
                $config->failure = null;
                $runtime->resolveActor($reference, fn($actor) => $actor);
                $config->failure = new RuntimeException('the configuration store is unavailable');
            }
            $failure = null;
            try {
                $runtime->resolveActor($reference, static function () use (&$ran): void {
                    $ran = true;
                });
            } catch (\Dapr\Exceptions\Http\NotFound $failure) {
            }

            self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $failure);
            self::assertSame('the configuration store is unavailable', $failure->getPrevious()?->getMessage());
        }
        self::assertFalse($ran);
    }

    /**
     * 011-R18 (fresh round 2). The factory hands one instance to `AliasA`, which retires, and to `AliasB`, which is idle.
     * `deactivateActor()` naming `HostedDeclared`, the type the class declares, picks neither activation. It is refused
     * as ambiguous instead of falling back to that type: no hook runs and no cache is cleared. Naming `AliasB` still
     * selects exactly that activation.
     */
    public function testADeactivationNamingATypeThatNoneOfTheInstancesActivationsHasIsRefused(): void
    {
        $runtime = $this->runtime(
            $this->getHttpClientStack([]),
            reuseInstances: true,
            cacheClass: HostedSuspendingFileCache::class,
        );
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        $actor = $runtime->resolveActor($a, fn($actor) => $actor);
        $runtime->resolveActor($b, fn($actor) => $actor);
        $this->writeCache($b, 'b');
        $this->writeCache(new ActorReference($this->id, 'HostedDeclared'), 'd');
        $retiring = new Fiber(static fn() => $runtime->deactivateActor($actor, 'AliasA'));
        $retiring->start();
        self::assertFalse($retiring->isTerminated(), 'AliasA retires, and its cache is being cleared');

        $refusal = null;
        try {
            $runtime->deactivateActor($actor, 'HostedDeclared');
        } catch (\Dapr\Exceptions\IllegalStateTransition $refusal) {
        } finally {
            while (!$retiring->isTerminated()) {
                $retiring->resume();
            }
        }

        self::assertInstanceOf(\Dapr\Exceptions\IllegalStateTransition::class, $refusal);
        self::assertStringContainsString("AliasA/{$this->id}, AliasB/{$this->id}", $refusal->getMessage());
        self::assertSame(1, HostedAliasActor::$deactivations, 'no other hook ran');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));

        $runtime->deactivateActor($actor, 'AliasB');

        self::assertSame(2, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('AliasB'), 'the named activation was deactivated');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'));
    }

    /** @return iterable<string, array{string}> */
    public static function ownersTakenMeanwhile(): iterable
    {
        yield 'an activation that reserves it' => ['reserved'];
        yield 'an activation that is idle' => ['idle'];
        yield 'an activation that retires' => ['retiring'];
    }

    /**
     * 011-R26 (fresh round 2). The runtime does not hold the instance when `deactivateActor($instance)` begins, so it asks
     * the instance for its type, and `getType()` waits on a Fiber. Meanwhile the factory hands that same instance to an
     * activation of `AliasA`. Once the type is known, the deactivation addresses that owner, as it would have at the
     * start, and not `HostedDeclared`: a reserved or retiring owner refuses it as busy, and an idle one is deactivated.
     * `HostedDeclared` keeps its cache, and no hook runs under it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ownersTakenMeanwhile')]
    public function testADeactivationAddressesTheActivationThatTookTheInstanceWhileItsTypeWasAskedFor(string $owner): void
    {
        $runtime = $this->runtime(
            $this->getHttpClientStack([]),
            reuseInstances: true,
            cacheClass: HostedSuspendingFileCache::class,
        );
        $a = new ActorReference($this->id, 'AliasA');
        $actor = $runtime->resolveActor($a, fn($actor) => $actor);
        $runtime->deactivateActor($actor);
        self::assertSame(1, HostedAliasActor::$deactivations, 'the runtime no longer holds the instance');
        $this->writeCache(new ActorReference($this->id, 'HostedDeclared'), 'd');
        HostedAliasActor::$whileNaming = static function (): void {
            HostedAliasActor::$whileNaming = null;
            Fiber::suspend();
        };
        $direct = new Fiber(static fn() => $runtime->deactivateActor($actor));
        $direct->start();
        self::assertFalse($direct->isTerminated(), 'the deactivation asks the instance for its type');

        $holder = null;
        if ($owner === 'reserved') {
            HostedAliasActor::$whileActivating = static function (): void {
                HostedAliasActor::$whileActivating = null;
                Fiber::suspend();
            };
            $holder = new Fiber(static fn(): mixed => $runtime->resolveActor($a, fn($actor) => $actor));
            $holder->start();
        } else {
            self::assertSame($actor, $runtime->resolveActor($a, fn($actor) => $actor), 'the factory reuses it');
            $this->writeCache($a, 'a');
        }
        if ($owner === 'retiring') {
            $holder = new Fiber(static fn() => $runtime->deactivateActor($actor, 'AliasA'));
            $holder->start();
        }
        self::assertFalse($holder?->isTerminated() ?? false, 'the owner waits');
        $hooksBefore = HostedAliasActor::$deactivations;

        $refusal = null;
        try {
            while (!$direct->isTerminated()) {
                $direct->resume();
            }
        } catch (\Dapr\Exceptions\Http\ActorBusy $refusal) {
        }
        while ($holder !== null && !$holder->isTerminated()) {
            $holder->resume();
        }

        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        if ($owner === 'idle') {
            self::assertNull($refusal);
            self::assertSame($hooksBefore + 1, HostedAliasActor::$deactivations, 'the owner was deactivated');
            self::assertSame([], $this->cacheFiles('AliasA'));

            return;
        }
        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame('AliasA', $refusal->reference->getActorType());
        self::assertSame($hooksBefore, HostedAliasActor::$deactivations, 'no hook ran for the refused call');
    }

    /** @return iterable<string, array{bool}> */
    public static function failedClearings(): iterable
    {
        yield 'the cache is cleared, and logging the failure throws' => [false];
        yield 'clearing the cache fails, and logging that throws' => [true];
    }

    /**
     * 011-R24 (fresh round 2). A deactivation of an instance the runtime does not hold ends while `AliasA` activates,
     * and leaves the stale cache to that activation. The activation fails, and the logger throws when it records the
     * failure, or when it records that clearing the cache failed. The cache is cleared once regardless of the logger,
     * and the call reports the activation's own `NotFound` with its root error.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failedClearings')]
    public function testAFailedActivationClearsTheCacheLeftToItAndReportsItsFailureWhenTheLoggerThrows(
        bool $clearingFails,
    ): void {
        $logger = new HostedScriptedLogger();
        $runtime = $this->runtime(
            $this->getHttpClientStack([new Response(204)]),
            cacheClass: HostedFaultyFileCache::class,
            logger: $logger,
        );
        $reference = new ActorReference($this->id, 'AliasA');
        [$deactivation, $activation] = $this->failingActivationAfterADeactivation($runtime, $reference);
        $deactivation->resume();
        self::assertTrue($deactivation->isTerminated(), 'the deactivation leaves the key to its activation');
        HostedFaultyFileCache::$failNextClear = $clearingFails;
        $logger->next[$clearingFails ? 'error' : 'critical'] = static fn() => throw new RuntimeException('no log');

        $failure = null;
        try {
            $activation->resume();
        } catch (\Dapr\Exceptions\Http\NotFound $failure) {
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $failure);
        self::assertSame('onActivation failed', $failure->getPrevious()?->getMessage(), 'the root error is kept');
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'the cache left to the activation was cleared once');
        if ($clearingFails) {
            self::assertSame(['value' => 'stale'], $this->cachedState('AliasA'), 'the failed clearing is not repeated');

            return;
        }
        self::assertSame([], $this->cacheFiles('AliasA'));
        $this->put($runtime, $reference, 'r');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
    }

    /**
     * 011-R24 (fresh round 2). The activation of `AliasA` fails, and the logger waits on a Fiber while it records that.
     * A deactivation of an instance the runtime does not hold ends meanwhile. Its clearing is not left to the failed
     * activation, which no longer clears anything: the stale cache is cleared once, and the activation still reports its
     * own `NotFound`.
     */
    public function testADeactivationThatEndsWhileAFailedActivationIsLoggedClearsTheCacheOnce(): void
    {
        $logger = new HostedScriptedLogger();
        $runtime = $this->runtime(
            $this->getHttpClientStack([new Response(204)]),
            cacheClass: HostedFaultyFileCache::class,
            logger: $logger,
        );
        $reference = new ActorReference($this->id, 'AliasA');
        [$deactivation, $activation] = $this->failingActivationAfterADeactivation($runtime, $reference);
        $logger->next['critical'] = static fn() => Fiber::suspend();

        $activation->resume();
        self::assertFalse($activation->isTerminated(), 'the logger waits');
        $deactivation->resume();
        self::assertTrue($deactivation->isTerminated());
        self::assertTrue($activation->isSuspended());
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'the cache clears while the logger waits');
        self::assertSame([], $this->cacheFiles('AliasA'));
        $failure = null;
        try {
            $activation->resume();
        } catch (\Dapr\Exceptions\Http\NotFound $failure) {
        }

        self::assertSame('onActivation failed', $failure?->getPrevious()?->getMessage());
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts);
        self::assertSame([], $this->cacheFiles('AliasA'));
        $this->put($runtime, $reference, 'r');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
    }

    /**
     * A deactivation of an instance the runtime does not hold finds `AliasA` vacant with a stale cache, and waits in
     * its hook. Then an activation of `AliasA` begins, and waits in `onActivation()`, which fails once resumed.
     *
     * @return array{Fiber, Fiber} The deactivation and the activation, both waiting
     */
    private function failingActivationAfterADeactivation(ActorRuntime $runtime, ActorReference $reference): array
    {
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $this->writeCache($reference, 'stale');
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $deactivation = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        $deactivation->start();
        HostedAliasActor::$whileActivating = static function (): void {
            HostedAliasActor::$whileActivating = null;
            Fiber::suspend();
            throw new RuntimeException('onActivation failed');
        };
        $activation = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'r'));
        $activation->start();
        self::assertFalse($deactivation->isTerminated());
        self::assertFalse($activation->isTerminated());

        return [$deactivation, $activation];
    }

    /**
     * 011-R19 (fresh round 2). The activation of `AliasA` fails, and the logger, while it records that, calls `AliasB`,
     * whose commit waits in another Fiber, and gets an `ActorBusy`. That refusal is not the callback's own: the
     * callback reports the failed activation as not found, never as a retryable `503`.
     */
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
            } catch (\Dapr\Exceptions\Http\ActorBusy $busy) {
                throw $busy;
            }
        };

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        $turnB->resume();

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $busy, 'the logger met a busy actor');
        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $response->getBody());
    }

    /** @return iterable<string, array{bool}> */
    public static function clearedKeys(): iterable
    {
        yield 'an idle activation' => [false];
        yield 'a vacant key, for an instance the runtime does not hold' => [true];
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function failedClearSchedules(): iterable
    {
        foreach (self::clearedKeys() as $key => [$vacant]) {
            yield "$key, replacement first" => [$vacant, true];
            yield "$key, waiting hook first" => [$vacant, false];
        }
    }

    /**
     * 011-R28 (fresh round 2). Two deactivations of `AliasA` overlap, and the first one's hook waits. The second one's
     * clearing fails, and its caller gets that failure. The first hook resumes and throws, and its caller gets that
     * error. Whether the replacement activates before or after the first hook resumes, the clearing is attempted once
     * and the replacement keeps its cache.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failedClearSchedules')]
    public function testAClearingThatFailsWhileAnotherDeactivationWaitsReportsEachFailureToItsOwnCaller(
        bool $vacant,
        bool $replacementFirst,
    ): void {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204), new Response(204)]);
        $runtime = $this->runtime($stack, cacheClass: HostedFaultyFileCache::class);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $vacant
            ? $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor)
            : $this->put($runtime, $reference, 'a');
        if ($vacant) {
            $this->writeCache($reference, 'stale');
        }
        $hooks = 0;
        HostedAliasActor::$whileDeactivating = static function () use (&$hooks): void {
            if (++$hooks === 1) {
                Fiber::suspend();
                throw new RuntimeException('the first hook failed');
            }
        };
        $first = new Fiber(static fn() => $runtime->deactivateActor($actor, 'AliasA'));
        $first->start();
        HostedFaultyFileCache::$failNextClear = true;

        $second = null;
        try {
            $runtime->deactivateActor($actor, 'AliasA');
        } catch (RuntimeException $second) {
        }
        $replacement = $replacementFirst ? $this->put($runtime, $reference, 'r') : null;
        $firstFailure = null;
        try {
            $first->resume();
        } catch (RuntimeException $firstFailure) {
        }

        self::assertSame('the cache store is unavailable', $second?->getMessage());
        self::assertSame('the first hook failed', $firstFailure?->getMessage());
        self::assertTrue($first->isTerminated());
        self::assertSame(2, HostedAliasActor::$deactivations);
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'the first deactivation did not clear again');
        $replacement ??= $this->put($runtime, $reference, 'r');
        self::assertNotSame($actor, $replacement);
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor), 'still active');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the replacement keeps its cache');
    }

    /** Runs `$call` and returns the `ActorBusy` it threw, or null when it was admitted. */
    private function refusal(Closure $call): ?\Dapr\Exceptions\Http\ActorBusy
    {
        try {
            $call();
        } catch (\Dapr\Exceptions\Http\ActorBusy $busy) {
            return $busy;
        }

        return null;
    }

    /** A sidecar transport that suspends the Fiber of the request until it is resumed, then answers `$response`. */
    private static function waitingSidecar(Response $response): Closure
    {
        return static function () use ($response): Response {
            Fiber::suspend();

            return $response;
        };
    }

    /**
     * Starts turn C in its own Fiber. Admitted, it writes `$value` and waits, as a turn that calls another actor would.
     *
     * @return Fiber Returns the refusal, or null when the turn ended successfully
     */
    private function startTurnC(ActorRuntime $runtime, ActorReference $reference, string $value): Fiber
    {
        $turn = new Fiber(static function () use ($runtime, $reference, $value): ?\Dapr\Exceptions\Http\ActorBusy {
            try {
                $runtime->resolveActor($reference, static function (Actor $actor) use ($runtime, $value): void {
                    $runtime->doMethod($actor, 'put', $value);
                    Fiber::suspend();
                });
            } catch (\Dapr\Exceptions\Http\ActorBusy $busy) {
                return $busy;
            }

            return null;
        });
        $turn->start();

        return $turn;
    }

    /** Lets turn C finish, if it still waits, and asserts it was refused before it ran rather than reporting success. */
    private function assertTurnCWasRefused(Fiber $turnC, ActorReference $reference, MockedHttpClientContainer $stack): void
    {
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
            \Dapr\Exceptions\Http\ActorBusy::class,
            $turnC->getReturn(),
            'turn C reported success, and the sidecar received ' . json_encode($sent),
        );
        self::assertSame($reference, $turnC->getReturn()->reference);
    }

    /**
     * The factory hands one instance to `AliasA` and `AliasB`. A turn on `AliasA` that resumes in its Fiber while a turn
     * on `AliasB` waits in another addresses `AliasA`.
     */
    public function testATurnResumedInItsFiberAddressesItsOwnAliasWhileAnotherTurnOnTheInstanceWaits(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost($stack, [
            'AliasA' => HostedAliasActor::class,
            'AliasB' => HostedAliasActor::class,
        ], reuseInstances: true);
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

    public function testHelpersAddressTheEnclosingTurnAgainAfterANestedTurnOnTheInstanceThrows(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost($stack, [
            'AliasA' => HostedAliasActor::class,
            'AliasB' => HostedAliasActor::class,
        ], reuseInstances: true);

        $runtime->resolveActor(
            new ActorReference($this->id, 'AliasA'),
            function (HostedAliasActor $actor) use ($runtime): void {
                try {
                    $runtime->resolveActor(
                        new ActorReference($this->id, 'AliasB'),
                        static function (HostedAliasActor $actor): never {
                            $actor->createTimer(new Timer('nested', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));

                            throw new \RuntimeException('the nested turn fails');
                        },
                    );
                } catch (\RuntimeException) {
                }
                $actor->createTimer(new Timer('enclosing', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
            },
        );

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

    /**
     * The factory hands one instance to `AliasA` and `AliasB`. Deactivating the idle `AliasA` after, or inside, a turn
     * on `AliasB` runs `onDeactivation()` with helpers that address `AliasA`; the enclosing `AliasB` turn keeps its own.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('idleDeactivationSites')]
    public function testDeactivatingTheIdleAliasOfAReusedInstanceScopesItsHelpersToThatAlias(bool $insideTurn): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost($stack, [
            'AliasA' => HostedAliasActor::class,
            'AliasB' => HostedAliasActor::class,
        ], reuseInstances: true);
        $b = new ActorReference($this->id, 'AliasB');
        $actor = $runtime->resolveActor(new ActorReference($this->id, 'AliasA'), fn($actor) => $actor);
        self::assertSame($actor, $runtime->resolveActor($b, fn($actor) => $actor), 'both aliases share the instance');
        HostedAliasActor::$whileDeactivating = static fn() => $actor->createTimer(
            new Timer('deactivate', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'),
        );

        if ($insideTurn) {
            $runtime->resolveActor($b, static function (HostedAliasActor $actor) use ($runtime): void {
                $runtime->deactivateActor($actor, 'AliasA');
                $actor->createTimer(new Timer('after', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
            });
        } else {
            $runtime->deactivateActor($actor, 'AliasA');
        }

        self::assertSame(
            [
                "/v1.0/actors/AliasA/{$this->id}/timers/deactivate",
                ...($insideTurn ? ["/v1.0/actors/AliasB/{$this->id}/timers/after"] : []),
            ],
            $this->paths($stack),
        );
    }

    /**
     * A factory that hands one instance to `AliasA` and `AliasB` makes it serve both activations. A reentrant call to
     * `AliasB` inside a turn on `AliasA` must not leave the helpers addressing `AliasB` once the turn resumes.
     */
    public function testHelpersOfAnInstanceTheFactoryReusesAddressTheTurnTheyRunIn(): void
    {
        HostedAliasActor::$timerOnActivation = true;
        $stack = $this->getHttpClientStack(array_fill(0, 6, new Response(204)));
        $factory = new HostedReusingFactory(new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($stack->client),
            LoggerInterface::class => new NullLogger(),
        ]));
        $handler = $this->handler($stack, MemoryCache::class, factory: $factory);
        HostedAliasActor::$betweenTimers = function () use ($handler): void {
            $nested = $this->call($handler, 'PUT', "/actors/AliasB/{$this->id}/method/timers");
            self::assertSame(200, $nested->getStatusCode(), (string) $nested->getBody());
        };

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/timers");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            [
                "/v1.0/actors/AliasA/{$this->id}/timers/tick",
                "/v1.0/actors/AliasA/{$this->id}/timers/before",
                "/v1.0/actors/AliasB/{$this->id}/timers/tick",
                "/v1.0/actors/AliasB/{$this->id}/timers/before",
                "/v1.0/actors/AliasB/{$this->id}/timers/after",
                "/v1.0/actors/AliasA/{$this->id}/timers/after",
            ],
            $this->paths($stack),
        );
    }

    /**
     * A factory that clones the instance it built first hands the `AliasB` activation a clone of the `AliasA` instance,
     * made after the runtime set up the original's helpers. A nested turn on the clone does not redirect the helpers of
     * the original, whose `AliasA` turn encloses it, and the clone addresses `AliasB`.
     */
    public function testTheHelpersOfAnInstanceAndOfItsCloneEachAddressTheirOwnTurn(): void
    {
        $stack = $this->getHttpClientStack(array_fill(0, 4, new Response(204)));
        [$runtime] = $this->recordingHost($stack, [
            'AliasA' => HostedAliasActor::class,
            'AliasB' => HostedAliasActor::class,
        ], cloneInstances: true);
        $timer = static fn(string $name): Timer => new Timer($name, new DateInterval('PT1S'), new DateInterval('PT1M'), 'put');

        $runtime->resolveActor(
            new ActorReference($this->id, 'AliasA'),
            function (HostedAliasActor $original) use ($runtime, $timer): void {
                $original->createTimer($timer('before'));
                $runtime->resolveActor(
                    new ActorReference($this->id, 'AliasB'),
                    static function (HostedAliasActor $clone) use ($original, $timer): void {
                        self::assertNotSame($original, $clone, 'the factory cloned the instance');
                        $original->createTimer($timer('original'));
                        $clone->createTimer($timer('clone'));
                    },
                );
                $original->createTimer($timer('after'));
            },
        );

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

    /** `ActorTrait` keeps no state of the runtime's, so a class that uses it may declare any property name. */
    public function testAnActorThatUsesActorTraitMayDeclareAPropertyNamedLikeTheRuntimeScope(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->handler($stack, MemoryCache::class, ['PropertyName' => HostedPropertyNameActor::class]);

        $response = $this->call($handler, 'PUT', "/actors/PropertyName/{$this->id}/method/own");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('["the actor\'s own"]', (string) $response->getBody());
        $this->assertRequestUri("/v1.0/actors/PropertyName/{$this->id}/reminders/wake", $stack->history[0]['request']);
    }

    /** @return iterable<string, array{bool}> */
    public static function helperSetups(): iterable
    {
        yield 'with helpers the runtime set up' => [true];
        yield 'with helpers left uninitialized' => [false];
    }

    /**
     * The factory hands one instance to `AliasA` and to `HostedDeclared`, the type the class declares, and both are
     * live. `deactivateActor($actor)` in a turn on `AliasA` deactivates `AliasA`, also after a nested turn on
     * `HostedDeclared` returned, and leaves `HostedDeclared` active with its cache.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('helperSetups')]
    public function testDeactivatingAReusedInstanceInATurnDeactivatesTheActivationOfThatTurn(bool $helpers): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $actors = ['AliasA' => HostedAliasActor::class, 'HostedDeclared' => HostedAliasActor::class];
        $runtime = $helpers
            ? $this->recordingHost($stack, $actors, reuseInstances: true)[0]
            : $this->runtime($stack, $actors, reuseInstances: true);
        $alias = new ActorReference($this->id, 'AliasA');
        $declared = new ActorReference($this->id, 'HostedDeclared');
        // The reused instance writes into the state of its first activation, so each activation loads a cache
        // written here.
        $this->writeCache($alias, 'a');
        $this->writeCache($declared, 'd');
        $actor = $runtime->resolveActor($declared, static fn(Actor $actor): mixed => $actor);
        self::assertSame($actor, $runtime->resolveActor($alias, static fn(Actor $actor): mixed => $actor), 'shared');
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'));
        if ($helpers) {
            HostedAliasActor::$whileDeactivating = static fn() => $actor->createTimer(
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
                'the hook addressed the alias of the turn',
            );
        }
        self::assertSame([], $this->cacheFiles('AliasA'), 'the alias of the turn left no cache');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertSame(2, HostedAliasActor::$activations);
        $runtime->resolveActor($declared, static fn(Actor $actor): mixed => $actor);
        self::assertSame(2, HostedAliasActor::$activations, 'the declared type is still active');
        $runtime->resolveActor($alias, static fn(Actor $actor): mixed => $actor);
        self::assertSame(3, HostedAliasActor::$activations, 'the alias of the turn starts afresh');
    }

    public function testAWithdrawnAliasCannotInvokeACachedActivation(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $config = new class (['AliasA' => HostedAliasActor::class], cacheClass: MemoryCache::class) extends ActorConfig {
            public bool $withdrawn = false;

            #[\Override]
            public function getActorClass(string $daprType): ?string
            {
                return $this->withdrawn ? null : parent::getActorClass($daprType);
            }
        };
        $handler = new DaprAppBuilder()->actorConfig($config)->httpClient($stack->client)->build();
        $path = "/actors/AliasA/{$this->id}/method/put";
        self::assertSame(200, $this->call($handler, 'PUT', $path, '"first"')->getStatusCode());
        self::assertSame(1, HostedAliasActor::$activations);

        $config->withdrawn = true;
        $response = $this->call($handler, 'PUT', $path, '"second"');

        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $response->getBody());
        self::assertCount(1, $stack->history);
    }

    public function testAnIdThatIsNotValidUtf8IsNotFoundBeforeAnythingRuns(): void
    {
        HostedAliasActor::$timerOnActivation = true;
        $stack = $this->getHttpClientStack([]);
        $handler = $this->handler($stack, MemoryCache::class);

        $response = $this->call($handler, 'PUT', '/actors/AliasA/%FF/method/put', '"x"');

        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $response->getBody());
        self::assertSame(0, HostedAliasActor::$activations, 'nothing was activated');
        self::assertSame([], $stack->history, 'nothing reached the sidecar');
    }

    /** Only the activation key is mapped to not found: an exception the turn throws passes through as it is. */
    public function testAJsonExceptionATurnThrowsIsNotMappedToNotFound(): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([]));
        $called = false;

        try {
            $runtime->resolveActor(new ActorReference("\xFF", 'AliasA'), static function () use (&$called): void {
                $called = true;
            });
            self::fail('an id that is not valid UTF-8 is not found');
        } catch (\Dapr\Exceptions\Http\NotFound) {
            self::assertFalse($called, 'the turn did not run');
        }

        $this->expectException(\JsonException::class);
        $runtime->resolveActor(new ActorReference($this->id, 'AliasA'), static fn(): never => throw new \JsonException('the turn\'s own'));
    }

    /** @return list<string> The path of each request the stack recorded, in order */
    private function paths(MockedHttpClientContainer $stack): array
    {
        return array_map(static fn(array $entry): string => $entry['request']->getUri()->getPath(), $stack->history);
    }

    /** Without a handler of its own, the runtime still points a handler the factory bound at the alias and id called. */
    public function testAFourArgumentRuntimeKeepsTheHandlerTheFactoryBoundAndAddressesTheRegisteredAliasAndId(): void
    {
        HostedAliasActor::$timerOnActivation = true;
        $host = $this->getHttpClientStack([new Response(204)]);
        $custom = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($host, boundHandler: $this->getNewActorHandler($custom->client));

        $this->put($runtime, new ActorReference($this->id, 'AliasA'), 'x');

        self::assertCount(1, $custom->history, 'the timer went through the handler the factory bound');
        $this->assertRequestMethod('POST', $custom->history[0]['request']);
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/timers/tick", $custom->history[0]['request']);
        self::assertCount(1, $host->history, 'the state commit went through the host');
        $this->assertRequestUri("/v1.0/actors/AliasA/{$this->id}/state", $host->history[0]['request']);
    }

    public function testAnActorThatOverridesTheTraitInitIsLeftToSetUpItsOwnHelpers(): void
    {
        $handler = $this->handler($this->getHttpClientStack([]), MemoryCache::class, [
            'Overridden' => HostedOverriddenInitActor::class,
        ]);

        $response = $this->call($handler, 'PUT', "/actors/Overridden/{$this->id}/method/helpersBound");

        self::assertSame('false', (string) $response->getBody(), 'neither its init() nor the trait method ran');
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

    /**
     * @param class-string<\Dapr\Actors\Cache\CacheInterface> $cacheClass
     * @param array<string, class-string> $actors
     */
    private function handler(
        MockedHttpClientContainer $stack,
        string $cacheClass,
        ?array $actors = null,
        ?ObjectFactory $factory = null,
    ): DaprAppHandler {
        $builder = new DaprAppBuilder()
            ->actorConfig(
                new ActorConfig(
                    $actors ?? ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class],
                    cacheClass: $cacheClass,
                ),
            )
            ->httpClient($stack->client);

        return ($factory === null ? $builder : $builder->objectFactory($factory))->build();
    }

    /**
     * A runtime built with the four constructor arguments, so it has no `ActorHandler` of its own.
     *
     * @param array<string, class-string>|null $actors
     * @param ActorHandler|null $boundHandler Bound to `HostedAliasActor` helpers by the object factory, as by a container
     * @param bool $reuseInstances Whether the object factory hands one actor instance to every activation
     * @param class-string<\Dapr\Actors\Cache\CacheInterface> $cacheClass
     */
    private function runtime(
        MockedHttpClientContainer $stack,
        ?array $actors = null,
        ?ActorHandler $boundHandler = null,
        bool $reuseInstances = false,
        string $cacheClass = FileCache::class,
        LoggerInterface $logger = new NullLogger(),
    ): ActorRuntime {
        $config = new ActorConfig(
            $actors ?? ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class],
            cacheClass: $cacheClass,
        );
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($stack->client),
            LoggerInterface::class => $logger,
        ]);
        if ($boundHandler !== null) {
            $factory = new HostedBindingFactory($factory, $boundHandler);
        }
        if ($reuseInstances) {
            $factory = new HostedReusingFactory($factory);
        }

        return new ActorRuntime($config, new ActorStateManager($config, $factory, $logger), $factory, $logger);
    }

    /**
     * Wires a {@see HostedRecordingRuntime} into the app handler, as a container that binds `ActorRuntime` to a subclass
     * does.
     *
     * @param array<string, class-string> $actors
     * @param bool $reuseInstances Whether the object factory hands one actor instance to every activation
     * @param bool $cloneInstances Whether the object factory hands every activation after the first a clone of the
     *                             first instance
     *
     * @return array{HostedRecordingRuntime, DaprAppHandler}
     */
    private function recordingHost(
        MockedHttpClientContainer $stack,
        array $actors,
        bool $reuseInstances = false,
        bool $cloneInstances = false,
        LoggerInterface $logger = new NullLogger(),
    ): array {
        $config = new ActorConfig($actors, cacheClass: FileCache::class);
        $actorHandler = $this->getNewActorHandler($stack->client);
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $actorHandler,
            LoggerInterface::class => $logger,
        ]);
        if ($reuseInstances || $cloneInstances) {
            $factory = new HostedReusingFactory($factory, $cloneInstances);
        }
        $runtime = new HostedRecordingRuntime(
            $config,
            new ActorStateManager($config, $factory, $logger),
            $factory,
            $logger,
            $actorHandler,
        );
        $psr17 = new HttpFactory();

        return [
            $runtime,
            new DaprAppHandler(
                $runtime,
                $config,
                new HealthCheck(),
                $psr17,
                $psr17,
                $logger,
                new HttpMiddlewareConfiguration(),
                new AppCallbacks(),
                new ObjectFactoryHandlerResolver($factory),
            ),
        ];
    }

    /** Writes `$value` in one turn and returns the instance that ran it. */
    private function put(ActorRuntime $runtime, ActorReference $reference, string $value): Actor
    {
        return $runtime->resolveActor($reference, static function (Actor $actor) use ($runtime, $value): Actor {
            $runtime->doMethod($actor, 'put', $value);

            return $actor;
        });
    }

    private function instance(DaprAppHandler $handler, string $id): int
    {
        return (int) (string) $this->call($handler, 'PUT', "/actors/Numbered/{$id}/method/instance")->getBody();
    }

    private function call(
        DaprAppHandler $handler,
        string $method,
        string $path,
        string $body = '',
    ): \Psr\Http\Message\ResponseInterface {
        return $handler->handle(new ServerRequest($method, $path, ['Content-Type' => 'application/json'], $body));
    }

    /** Where `FileCache` keeps the entries of one actor. Only directories registered in `setUp()` are removed. */
    private function cacheDirectory(string $actorType, string $id): string
    {
        return sys_get_temp_dir() . '/actor-cache/' . hash('sha256', $actorType) . '/' . hash('sha256', $id);
    }

    /** @return list<string> */
    private function cacheFiles(string $actorType, ?string $id = null): array
    {
        $directory = $this->cacheDirectory($actorType, $id ?? $this->id);
        self::assertContains($directory, $this->cacheDirectories, 'tearDown() removes this cache directory');

        return glob($directory . '/*.actor') ?: [];
    }

    /** Writes the value of `HostedAliasState` to the file cache of `$reference`, as a flush of its state would. */
    private function writeCache(ActorReference $reference, string $value): void
    {
        $cache = new FileCache($reference, HostedAliasState::class);
        $cache->setKey('value', $value);
        $cache->flushCache();
        self::assertSame(['value' => $value], $this->cachedState($reference->getActorType(), $reference->getActorId()));
    }

    private function cachedState(string $actorType, ?string $id = null): mixed
    {
        $files = $this->cacheFiles($actorType, $id);
        self::assertCount(1, $files);

        return json_decode((string) file_get_contents($files[0]), true);
    }
}
