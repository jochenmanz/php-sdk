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

final class HostedSuspendingFileCache extends FileCache
{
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

final class HostedFaultyFileCache extends FileCache
{
    public static bool $failNextClear = false;
    public static bool $suspendNextReset = false;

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

final class HostedScriptedLogger extends \Psr\Log\AbstractLogger
{
    /** @var array<string, Closure> Runs once, at the next record of its level */
    public array $next = [];

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
        $action = $this->next[$level] ?? null;
        unset($this->next[$level]);
        if ($action !== null) {
            $action();
        }
    }
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedAliasActorApi
{
    public function put(string $value): void;

    public function timers(): void;
}

final class HostedAliasActor extends AbstractActor implements HostedAliasActorApi
{
    public static bool $timerOnActivation = false;
    public static bool $writeOnDeactivation = false;
    public static int $activations = 0;
    public static int $deactivations = 0;

    public static ?Closure $whileActivating = null;

    public static ?Closure $whileDeactivating = null;

    public static ?Closure $betweenTimers = null;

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

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedNumericActorApi
{
    public function put(string $value): void;

    public function instance(): int;

    public function reenter(): void;
}

final class HostedNumericActor extends AbstractActor implements HostedNumericActorApi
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

    public function instance(): int
    {
        return $this->instance;
    }

    public static ?Closure $inTurn = null;

    public function reenter(): void
    {
        if (self::$inTurn !== null) {
            (self::$inTurn)();
        }
    }
}

final class HostedRecordingRuntime extends ActorRuntime
{
    /** @var list<array{string, ?string}> The id each instance reports and the type the override was given */
    public array $deactivations = [];

    public ?Closure $beforeDeactivating = null;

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

final class HostedCollisionFactory implements ObjectFactory
{
    private ?object $original = null;
    private int $activations = 0;

    public function __construct(private readonly ObjectFactory $inner) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        if (!is_subclass_of($class, Actor::class)) {
            return $this->inner->make($class, $parameters);
        }
        $this->activations++;
        if ($this->activations === 1) {
            return $this->original = $this->inner->make($class, $parameters);
        }
        return $this->activations === 2 ? $this->inner->make($class, $parameters) : $this->original;
    }
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedOverriddenInitActorApi
{
    public function helpersBound(): bool;
}

final class HostedOverriddenInitActor implements Actor, HostedOverriddenInitActorApi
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

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedOwnInitActorApi
{
    public function ping(): string;
}

final class HostedOwnInitActor implements Actor, HostedOwnInitActorApi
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
    public function deleteTimer(string $name): void {}

    #[\Override]
    public function createTimer(Timer $timer): void {}

    #[\Override]
    public function deleteReminder(string $name): void {}

    #[\Override]
    public function getReminder(string $name): ?Reminder
    {
        return null;
    }

    #[\Override]
    public function createReminder(Reminder $reminder): void {}

    public function ping(): string
    {
        return 'pong';
    }
}

final class HostedActorIdentityTest extends DaprTests
{
    /** @var list<string> */
    private array $cacheDirectories = [];

    private string $id;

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

    public function testAnUnownedInstanceDoesNotDeactivateTheLiveActivationItsIdentityCollidesWith(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $runtime = $this->runtime($stack);
        $reference = new ActorReference($this->id, 'AliasA');
        $live = $this->put($runtime, $reference, 'a');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);

        $runtime->deactivateActor($stranger, 'AliasA');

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
        self::assertSame($clonedNumber, $this->instance($handler, $this->plainId), 'both ids came from one prototype');
        self::assertSame(['value' => 'padded'], $this->cachedState('Numbered', $this->paddedId));

        $response = $this->call($handler, 'DELETE', "/actors/Numbered/{$this->paddedId}");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([[$this->plainId, 'Numbered']], $runtime->deactivations, 'the override was called');
        self::assertSame([$this->paddedId], HostedNumericActor::$deactivatedIds, 'only the addressed id deactivated');
        self::assertSame([], $this->cacheFiles('Numbered', $this->paddedId), 'the addressed id left no cache');
    }

    public function testAnActivationThatAnUnownedInstanceStartsWhileDeactivatingIsRefusedUntilEvictionEnds(): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([new Response(204)]));
        $reference = new ActorReference($this->id, 'AliasA');
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $this->writeCache($reference, 'stale');
        $refusal = null;
        HostedAliasActor::$whileDeactivating = function () use ($runtime, $reference, &$refusal): void {
            HostedAliasActor::$whileDeactivating = null;
            $refusal = $this->refusal(fn(): Actor => $this->put($runtime, $reference, 'fresh'));
        };

        $runtime->deactivateActor($stranger, 'AliasA');

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame($reference, $refusal->reference);
        self::assertSame([], $this->cacheFiles('AliasA'), 'the stale cache was cleared');

        $fresh = $this->put($runtime, $reference, 'fresh');
        self::assertNotSame($stranger, $fresh);
        self::assertSame(['value' => 'fresh'], $this->cachedState('AliasA'), 'the retry keeps its cache');
        self::assertSame($fresh, $runtime->resolveActor($reference, fn($actor) => $actor), 'and stays active');
    }

    public function testAnActivationOfTheSameInstanceThatItsOwnUnheldDeactivationStartsIsRefusedThenSequentiallyReused(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        [$runtime] = $this->recordingHost($stack, ['AliasA' => HostedAliasActor::class], reuseInstances: true);
        $reference = new ActorReference($this->id, 'AliasA');
        $actor = $this->put($runtime, $reference, 'a');
        $runtime->deactivateActor($actor);
        self::assertSame([], $this->cacheFiles('AliasA'), 'the instance is no longer held, and its cache is gone');
        $this->writeCache($reference, 'stale');
        $refusal = null;
        HostedAliasActor::$whileDeactivating = function () use ($runtime, $reference, &$refusal): void {
            HostedAliasActor::$whileDeactivating = null;
            $refusal = $this->refusal(static fn(): mixed => $runtime->resolveActor($reference, fn($actor) => $actor));
        };

        $runtime->deactivateActor($actor, 'AliasA');

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame($reference, $refusal->reference);
        self::assertSame(1, HostedAliasActor::$activations, 'the refused activation did not run');
        self::assertSame([], $this->cacheFiles('AliasA'), 'the stale cache was cleared');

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
            } catch (\Dapr\Exceptions\Http\NotFound $dupDuringEvict) {
            }
        };

        $runtime->deactivateActor($actor, 'AliasA');
        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $dupDuringEvict);
        self::assertStringContainsString('already held by live activation', $dupDuringEvict->getMessage());

        $crossKeyBusy = null;
        HostedAliasActor::$whileDeactivating = function () use ($runtime, $actor, &$crossKeyBusy): void {
            HostedAliasActor::$whileDeactivating = null;
            $crossKeyBusy = $this->refusal(static fn() => $runtime->deactivateActor($actor, 'AliasB'));
        };
        $runtime->deactivateActor($actor, 'AliasA');
        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $crossKeyBusy);
        self::assertSame('AliasA', $crossKeyBusy->reference->getActorType());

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
            } catch (\Dapr\Exceptions\Http\NotFound $dupDuringCollision) {
            }
        };

        $collisionRuntime->deactivateActor($unheldForCollision, 'AliasA');
        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $sameKeyBusyAfterVacate);
        self::assertSame('AliasA', $sameKeyBusyAfterVacate->reference->getActorType());
        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $dupDuringCollision);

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
                $reference->getActorType(),
            )));

        $direct->start();
        $callback->start();
        self::assertTrue($callback->isTerminated(), 'the nested deactivation returns without running the hook again');
        self::assertSame(0, HostedSuspendingFileCache::$clears, 'the outermost deactivation owns clearing');

        $direct->resume();
        self::assertFalse($direct->isTerminated(), 'the outermost deactivation suspends in Clearing');
        $whileClearing = $this->refusal(fn(): Actor => $this->put($runtime, $reference, 'early'));
        $deactivateWhileClearing = $this->refusal(static fn() => $runtime->deactivateActor($actor));
        $direct->resume();
        $replacement = $this->put($runtime, $reference, 'r');

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $whileClearing);
        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $deactivateWhileClearing);
        self::assertTrue($direct->isTerminated());
        self::assertSame(1, HostedAliasActor::$deactivations, 'onDeactivation() ran once');
        self::assertSame(1, HostedSuspendingFileCache::$clears, 'cache cleared once');
        self::assertNotSame($actor, $replacement);
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the replacement keeps its cache');
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor), 'and stays active');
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
        self::assertTrue($turn->isTerminated(), 'the nested turn finished its loan');
        self::assertCount(1, $stack->history, 'the outermost deactivation turn has not committed yet');

        $deactivation->resume();
        self::assertFalse($deactivation->isTerminated(), 'the outermost commit waits on the sidecar');
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'the commit has not ended');

        $deactivation->resume();
        self::assertTrue($deactivation->isTerminated());
        self::assertSame($actor, $turn->getReturn());
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"value","value":"b"}}]',
            $stack->history[1]['request'],
        );
        self::assertSame([], $this->cacheFiles('AliasA'), 'cleared after the commit');
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertNotSame($actor, $runtime->resolveActor($reference, fn($actor) => $actor), 'activated afresh');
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

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $duringHook);
        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $duringClear);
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

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame('AliasA', $refusal->reference->getActorType());
        self::assertSame(1, HostedAliasActor::$deactivations, 'the hook did not run again');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertSame([], $this->cacheFiles('AliasA'));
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

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame(1, HostedAliasActor::$activations);
        self::assertSame(
            $first->getReturn(),
            $this->put($runtime, $reference, 'b'),
            'the retry ran on that activation',
        );
        self::assertSame(['value' => 'b'], $this->cachedState('AliasA'));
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
        self::assertSame(1, HostedAliasActor::$deactivations, 'the overlapping deactivation did not run the hook');
        self::assertSame(0, HostedSuspendingFileCache::$clears, 'the overlapping deactivation did not clear');

        $first->resume();
        self::assertFalse($first->isTerminated(), 'the first deactivation now owns Clearing');
        $refusal = $this->refusal($deactivate);
        $first->resume();

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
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
        yield 'while the first runs its hook' => [false];
        yield 'while the first clears the cache' => [true];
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
            self::assertFalse($first->isTerminated(), 'the first deactivation now clears the cache');
        }
        $refusal = $this->refusal(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        while (!$first->isTerminated()) {
            $first->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame(1, HostedAliasActor::$deactivations);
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

        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $failure);
        self::assertSame('onActivation failed', $failure->getPrevious()?->getMessage(), 'the root error is kept');
        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $whileClearing, 'refused while clearing');
        self::assertSame(1, HostedSuspendingFileCache::$clears, 'cleared once for both deactivations');
        self::assertSame([], $this->cacheFiles('AliasA'), 'no turn reads the stale cache');
        self::assertCount(0, $stack->history);
    }

    public function testAnUnnamedDeactivationOfAnInstanceThatSeveralActivationsHoldIsRefused(): void
    {
        $logger = new HostedScriptedLogger();
        $runtime = $this->runtime(
            $this->getHttpClientStack([]),
            reuseInstances: true,
            cacheClass: HostedSuspendingFileCache::class,
            logger: $logger,
        );
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        $actor = $runtime->resolveActor($a, fn($actor) => $actor);
        $this->writeCache($a, 'a');
        $this->writeCache($b, 'b');
        $this->writeCache(new ActorReference($this->id, 'HostedDeclared'), 'd');

        $whileIdle = null;
        try {
            $runtime->resolveActor($b, fn($actor) => $actor);
        } catch (\Dapr\Exceptions\Http\NotFound $whileIdle) {
        }
        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $whileIdle);
        self::assertStringContainsString('AliasA', $whileIdle->getMessage());
        self::assertStringContainsString($this->id, $whileIdle->getMessage());
        self::assertTrue(
            array_any(
                $logger->records,
                fn(array $r): bool => $r['level'] === 'critical'
                && str_contains((string) ($r['context']['owner'] ?? ''), 'AliasA'),
            ),
            'logs a critical diagnostic naming the existing holder',
        );
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'the existing holder keeps its cache');

        $retiring = new Fiber(static fn() => $runtime->deactivateActor($actor, 'AliasA'));
        $retiring->start();
        self::assertFalse($retiring->isTerminated(), 'AliasA retires, and its cache is being cleared');

        $whileClearing = null;
        try {
            $runtime->resolveActor($b, fn($actor) => $actor);
        } catch (\Dapr\Exceptions\Http\NotFound $whileClearing) {
        } finally {
            $retiring->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $whileClearing);
        self::assertStringContainsString('AliasA', $whileClearing->getMessage());
        self::assertSame(1, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('AliasA'));
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');

        self::assertSame(
            $actor,
            $runtime->resolveActor($b, fn($actor) => $actor),
            'sequential reuse after clear works',
        );
        $runtime->deactivateActor($actor);

        self::assertSame(2, HostedAliasActor::$deactivations);
        self::assertSame([], $this->cacheFiles('AliasB'), 'the sole holder was deactivated');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'));
    }

    /** @return iterable<string, array{bool}> */
    public static function activationHosts(): iterable
    {
        yield 'through the callback, with helpers' => [true];
        yield 'through a four-argument runtime, without helpers' => [false];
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
        } catch (\Dapr\Exceptions\Http\NotFound $failure) {
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $failure);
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
            } catch (\Dapr\Exceptions\Http\NotFound $duplicate) {
            }
        } finally {
            $activation->resume();
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame($a, $refusal->reference);
        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $duplicate);
        self::assertStringContainsString('AliasA', $duplicate->getMessage());
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'once activated, the turn ran');
        self::assertSame(0, HostedAliasActor::$deactivations, 'no hook ran');
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertSame($instance, $activation->getReturn(), 'the activation completed');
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
            $work[] = "{$reference->getActorType()}/{$reference->getActorId()}";
            $runtime->resolveActor($other, static fn() => null);
        };

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        $turnB->resume();

        self::assertSame(["AliasA/{$this->id}"], $work, 'the override worked before the busy call');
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
        self::assertSame(200, $this->call($handler, 'PUT', $path, '"b"')->getStatusCode(), 'the retry succeeds');
    }

    public function testANotFoundThatAnActorTurnRaisesFailsItsCallback(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        [$runtime, $handler] = $this->recordingHost($stack, ['AliasA' => HostedAliasActor::class]);
        $missing = new ActorReference($this->id, 'Unregistered');
        HostedAliasActor::$betweenTimers = static fn(): mixed => $runtime->resolveActor($missing, static fn() => null);

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/timers");

        self::assertSame(500, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_CALLBACK_FAILED', (string) $response->getBody());
        self::assertContains("/v1.0/actors/AliasA/{$this->id}/timers/before", $this->paths($stack));
    }

    public function testANotFoundThatAResolveActorOverrideRaisesFailsTheCallback(): void
    {
        $stack = $this->getHttpClientStack([]);
        [$runtime, $handler] = $this->recordingHost($stack, ['AliasA' => HostedAliasActor::class]);
        $missing = new ActorReference($this->id, 'Unregistered');
        $work = [];
        $runtime->beforeResolving = static function (ActorReference $reference) use ($runtime, $missing, &$work): void {
            $work[] = "{$reference->getActorType()}/{$reference->getActorId()}";
            $runtime->resolveActor($missing, static fn() => null);
        };

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');

        self::assertSame(["AliasA/{$this->id}"], $work, 'the override worked before the missing lookup');
        self::assertSame(500, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('ERR_CALLBACK_FAILED', (string) $response->getBody());
    }

    public function testTheCallbackThroughARuntimeSubclassAnswers404WhenItsOwnCallIsNotFound(): void
    {
        $stack = $this->getHttpClientStack([]);
        [, $handler] = $this->recordingHost($stack, ['AliasA' => HostedAliasActor::class]);

        $unregistered = $this->call($handler, 'PUT', "/actors/Unregistered/{$this->id}/method/put", '"a"');
        self::assertSame(404, $unregistered->getStatusCode(), (string) $unregistered->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $unregistered->getBody());

        HostedAliasActor::$whileActivating = static function (): never {
            HostedAliasActor::$whileActivating = null;
            throw new RuntimeException('onActivation failed');
        };
        $failedActivation = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        self::assertSame(404, $failedActivation->getStatusCode(), (string) $failedActivation->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $failedActivation->getBody());
    }

    public function testAThrowingLoggerDuringDuplicateInstanceRejectionLeavesTheExistingHolderIntact(): void
    {
        $logger = new HostedScriptedLogger();
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $factory = new HostedReusingFactory(new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($stack->client),
            LoggerInterface::class => $logger,
        ]));
        $handler = $this->handler($stack, FileCache::class, factory: $factory, logger: $logger);

        $first = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));

        $logger->next['critical'] = static fn(): never => throw new RuntimeException('logger down');
        $duplicate = $this->call($handler, 'PUT', "/actors/AliasB/{$this->id}/method/put", '"b"');

        self::assertSame(404, $duplicate->getStatusCode(), (string) $duplicate->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $duplicate->getBody());
        self::assertStringContainsString('AliasA', (string) $duplicate->getBody());
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'the existing holder keeps its cache');

        $followUp = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a2"');
        self::assertSame(200, $followUp->getStatusCode(), (string) $followUp->getBody());
        self::assertSame(1, HostedAliasActor::$activations, 'the existing activation stays live');
        self::assertSame(['value' => 'a2'], $this->cachedState('AliasA'));
    }

    public function testDuplicateInstanceCriticalLogSuspendsAfterVacatingSlotSoTargetKeyIsNotBusy(): void
    {
        $logger = new HostedScriptedLogger();
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $inner = new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($stack->client),
            LoggerInterface::class => $logger,
        ]);
        $factory = new class($inner) implements ObjectFactory {
            public ?Actor $reuseNext = null;

            public function __construct(
                private readonly ObjectFactory $inner,
            ) {}

            #[\Override]
            public function make(string $class, array $parameters = []): object
            {
                if (is_subclass_of($class, Actor::class) && $this->reuseNext !== null) {
                    $reused = $this->reuseNext;
                    $this->reuseNext = null;

                    return $reused;
                }

                return $this->inner->make($class, $parameters);
            }
        };
        $config = new ActorConfig([
            'AliasA' => HostedAliasActor::class,
            'AliasB' => HostedAliasActor::class,
        ], cacheClass: FileCache::class);
        $actorHandler = $this->getNewActorHandler($stack->client);
        $runtime = new ActorRuntime(
            $config,
            new ActorStateManager($config, $factory, $logger),
            $factory,
            $logger,
            $actorHandler,
        );
        $a = new ActorReference($this->id, 'AliasA');
        $b = new ActorReference($this->id, 'AliasB');
        $actorA = $this->put($runtime, $a, 'a');

        $factory->reuseNext = $actorA;
        $logger->next['critical'] = static function (): void {
            Fiber::suspend();
        };

        $duplicate = new Fiber(fn(): Actor => $this->put($runtime, $b, 'dup-b'));
        $duplicate->start();
        self::assertTrue($duplicate->isSuspended(), 'suspended inside duplicate-instance CRITICAL log');

        $actorB = $this->put($runtime, $b, 'fresh-b');
        self::assertNotSame($actorA, $actorB);
        self::assertSame(['value' => 'fresh-b'], $this->cachedState('AliasB'));

        $failure = null;
        try {
            $duplicate->resume();
        } catch (\Dapr\Exceptions\Http\NotFound $failure) {
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $failure);
        self::assertStringContainsString('AliasA', $failure->getMessage());
        self::assertSame($actorA, $runtime->resolveActor($a, static fn(Actor $actor): Actor => $actor));
        self::assertSame($actorB, $runtime->resolveActor($b, static fn(Actor $actor): Actor => $actor));
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));
        self::assertSame(['value' => 'fresh-b'], $this->cachedState('AliasB'));
    }

    public function testPreActivationClearFailureOnDirtyKeyAnswers404AndKeepsKeyDirtyUntilClearSucceeds(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->handler($stack, HostedFaultyFileCache::class);

        $first = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a"');
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        self::assertSame(1, HostedAliasActor::$activations);
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));

        HostedFaultyFileCache::$failNextClear = true;
        $failedDeact = $this->call($handler, 'DELETE', "/actors/AliasA/{$this->id}");
        self::assertSame(500, $failedDeact->getStatusCode(), (string) $failedDeact->getBody());
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts);
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));

        HostedFaultyFileCache::$failNextClear = true;
        $failedAct = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"b"');
        self::assertSame(404, $failedAct->getStatusCode(), (string) $failedAct->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $failedAct->getBody());
        self::assertSame(2, HostedFaultyFileCache::$clearAttempts);
        self::assertSame(1, HostedAliasActor::$activations, 'failed pre-activation clear did not activate the actor');

        $recovered = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"b"');
        self::assertSame(200, $recovered->getStatusCode(), (string) $recovered->getBody());
        self::assertSame(3, HostedFaultyFileCache::$clearAttempts, 'retry still ran pre-activation clearActor()');
        self::assertSame(2, HostedAliasActor::$activations);
        self::assertSame(['value' => 'b'], $this->cachedState('AliasA'));
    }

    public function testRealFileCacheClearFailureMarksKeyDirtyAndFailsPreActivationUntilFilesystemRecovers(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->handler($stack, FileCache::class);
        $obstruction = $this->cacheDirectory('AliasA', $this->id) . DIRECTORY_SEPARATOR . '000-obstruction-dir';

        try {
            $first = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"stale-on-disk"');
            self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
            self::assertSame(['value' => 'stale-on-disk'], $this->cachedState('AliasA'));

            mkdir($obstruction);
            $failedDeact = $this->call($handler, 'DELETE', "/actors/AliasA/{$this->id}");
            self::assertSame(500, $failedDeact->getStatusCode(), (string) $failedDeact->getBody());
            self::assertSame(['value' => 'stale-on-disk'], $this->cachedState('AliasA'));

            $failedAct = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"fresh"');
            self::assertSame(404, $failedAct->getStatusCode(), (string) $failedAct->getBody());
            self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $failedAct->getBody());
            self::assertSame(1, HostedAliasActor::$activations, 'failed pre-activation clear must not activate');
            self::assertSame(['value' => 'stale-on-disk'], $this->cachedState('AliasA'));

            rmdir($obstruction);
            $recovered = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"fresh"');
            self::assertSame(200, $recovered->getStatusCode(), (string) $recovered->getBody());
            self::assertSame(2, HostedAliasActor::$activations);
            self::assertSame(['value' => 'fresh'], $this->cachedState('AliasA'));
        } finally {
            if (is_dir($obstruction)) {
                rmdir($obstruction);
            }
        }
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
        } catch (\Dapr\Exceptions\Http\NotFound $unheldError) {
        }
        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $unheldError);
        self::assertSame(1, HostedAliasActor::$deactivations);

        HostedAliasActor::$whileNaming = static function (): void {
            HostedAliasActor::$whileNaming = null;
            Fiber::suspend();
        };
        $deact = new Fiber(static fn() => $runtime->deactivateActor($actor, "\xFF"));
        $deact->start();
        self::assertTrue($deact->isSuspended());

        self::assertSame($actor, $runtime->resolveActor($a, static fn(Actor $actor): Actor => $actor));
        $this->writeCache($a, 'a');

        $deact->resume();
        self::assertTrue($deact->isTerminated());
        self::assertSame(
            2,
            HostedAliasActor::$deactivations,
            'bound owner was deactivated despite invalid fallback type',
        );
        self::assertSame([], $this->cacheFiles('AliasA'));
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

        self::assertSame(1, HostedAliasActor::$deactivations, 'the unheld instance ran onDeactivation()');
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'the live activation keeps its cache');
        self::assertSame($live, $runtime->resolveActor($reference, fn($actor) => $actor), 'and stays active');
    }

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
        $this->writeCache($a, 'a');
        $this->writeCache($b, 'b');
        $this->writeCache(new ActorReference($this->id, 'HostedDeclared'), 'd');
        $retiring = new Fiber(static fn() => $runtime->deactivateActor($actor, 'AliasA'));
        $retiring->start();
        self::assertFalse($retiring->isTerminated(), 'AliasA retires, and its cache is being cleared');

        $refusal = null;
        $duplicate = null;
        try {
            $refusal = $this->refusal(static fn() => $runtime->deactivateActor($actor, 'HostedDeclared'));
            try {
                $runtime->resolveActor($b, fn($actor) => $actor);
            } catch (\Dapr\Exceptions\Http\NotFound $duplicate) {
            }
        } finally {
            while (!$retiring->isTerminated()) {
                $retiring->resume();
            }
        }

        self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $refusal);
        self::assertSame('AliasA', $refusal->reference->getActorType());
        self::assertInstanceOf(\Dapr\Exceptions\Http\NotFound::class, $duplicate);
        self::assertStringContainsString('AliasA', $duplicate->getMessage());
        self::assertSame(1, HostedAliasActor::$deactivations, 'no other hook ran');
        self::assertSame([], $this->cacheFiles('AliasA'));
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'), 'the declared type keeps its cache');
        self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));

        self::assertSame($actor, $runtime->resolveActor($b, fn($actor) => $actor));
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

    #[\PHPUnit\Framework\Attributes\DataProvider('failedClearings')]
    public function testAFailedActivationClearsTheCacheLeftToItAndReportsItsFailureWhenTheLoggerThrows(bool $clearingFails): void
    {
        $logger = new HostedScriptedLogger();
        $runtime = $this->runtime(
            $this->getHttpClientStack([new Response(204)]),
            cacheClass: HostedFaultyFileCache::class,
            logger: $logger,
        );
        $reference = new ActorReference($this->id, 'AliasA');
        [$deactivation, $activation] = $this->failingActivationWithUnheldDeactivation($runtime, $reference);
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
            $this->put($runtime, $reference, 'r');
            self::assertSame(2, HostedFaultyFileCache::$clearAttempts, 'dirty key cleared before next activation');
            self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));

            return;
        }
        self::assertSame([], $this->cacheFiles('AliasA'));
        $this->put($runtime, $reference, 'r');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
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
        self::assertFalse($activation->isTerminated(), 'the logger waits');
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'the failed activation cleared the cache once');
        $deactivation->resume();
        self::assertTrue($deactivation->isTerminated());
        self::assertTrue($activation->isSuspended());
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'the unheld deactivation did not clear again');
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
     * Starts an activation of `AliasA` that waits in `onActivation()` (and fails once resumed), then starts an unheld
     * deactivation while `AliasA` is `Activating` so `deferredClear` is recorded and the unheld hook suspends.
     *
     * @return array{Fiber, Fiber} The deactivation and the activation, both waiting
     */
    private function failingActivationWithUnheldDeactivation(ActorRuntime $runtime, ActorReference $reference): array
    {
        $stranger = $this->runtime($this->getHttpClientStack([]))->resolveActor($reference, fn($actor) => $actor);
        $this->writeCache($reference, 'stale');
        HostedAliasActor::$whileActivating = static function (): void {
            HostedAliasActor::$whileActivating = null;
            Fiber::suspend();
            throw new RuntimeException('onActivation failed');
        };
        $activation = new Fiber(fn(): Actor => $this->put($runtime, $reference, 'r'));
        $activation->start();
        HostedAliasActor::$whileDeactivating = static function (): void {
            HostedAliasActor::$whileDeactivating = null;
            Fiber::suspend();
        };
        $deactivation = new Fiber(static fn() => $runtime->deactivateActor($stranger, 'AliasA'));
        $deactivation->start();
        self::assertFalse($deactivation->isTerminated());
        self::assertFalse($activation->isTerminated());

        return [$deactivation, $activation];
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
            self::assertInstanceOf(\Dapr\Exceptions\Http\ActorBusy::class, $secondBusy);
        } else {
            self::assertNull($secondBusy, 'the second deactivation nested on the live activation without error');
        }

        $firstFailure = null;
        try {
            $first->resume();
        } catch (RuntimeException $firstFailure) {
        }

        self::assertSame('the cache store is unavailable', $firstFailure?->getMessage());
        self::assertTrue($first->isTerminated());
        self::assertSame(1, HostedAliasActor::$deactivations, 'onDeactivation() ran once');
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'the failed clearing was attempted once');

        $replacement = $this->put($runtime, $reference, 'r');
        self::assertSame(2, HostedFaultyFileCache::$clearAttempts, 'the dirty key cleared stale cache before reading');
        self::assertNotSame($actor, $replacement);
        self::assertSame($replacement, $runtime->resolveActor($reference, fn($actor) => $actor), 'still active');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'), 'the replacement keeps its cache');
    }

    private function refusal(Closure $call): ?\Dapr\Exceptions\Http\ActorBusy
    {
        try {
            $call();
        } catch (\Dapr\Exceptions\Http\ActorBusy $busy) {
            return $busy;
        }

        return null;
    }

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
            \Dapr\Exceptions\Http\ActorBusy::class,
            $turnC->getReturn(),
            'turn C reported success, and the sidecar received ' . json_encode($sent),
        );
        self::assertSame($reference, $turnC->getReturn()->reference);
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
        self::assertNotSame($actorA, $actorB, 'each live activation holds its own cloned instance');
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

    public function testConcurrentInstanceReuseFailsWith404AndSequentialReuseAfterDeactivationSucceeds(): void
    {
        HostedAliasActor::$timerOnActivation = true;
        $logger = new HostedScriptedLogger();
        $stack = $this->getHttpClientStack(array_fill(0, 6, new Response(204)));
        $factory = new HostedReusingFactory(new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($stack->client),
            LoggerInterface::class => $logger,
        ]));
        $handler = $this->handler($stack, MemoryCache::class, factory: $factory, logger: $logger);
        $nestedResponse = null;
        HostedAliasActor::$betweenTimers = function () use ($handler, &$nestedResponse): void {
            $nestedResponse = $this->call($handler, 'PUT', "/actors/AliasB/{$this->id}/method/timers");
        };

        $response = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/timers");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertNotNull($nestedResponse);
        self::assertSame(404, $nestedResponse->getStatusCode(), (string) $nestedResponse->getBody());
        self::assertStringContainsString('ERR_ACTOR_NOT_FOUND', (string) $nestedResponse->getBody());
        self::assertStringContainsString('AliasA', (string) $nestedResponse->getBody());
        self::assertTrue(
            array_any(
                $logger->records,
                fn(array $r): bool => (
                    $r['level'] === 'critical'
                    && str_contains((string) ($r['context']['owner'] ?? ''), 'AliasA')
                    && ($r['context']['type'] ?? null) === 'AliasB'
                ),
            ),
            'logs a critical diagnostic naming both the attempted and existing keys',
        );
        self::assertSame(
            [
                "/v1.0/actors/AliasA/{$this->id}/timers/tick",
                "/v1.0/actors/AliasA/{$this->id}/timers/before",
                "/v1.0/actors/AliasA/{$this->id}/timers/after",
            ],
            $this->paths($stack),
            'AliasA finished its turn untouched',
        );

        self::assertSame(200, $this->call($handler, 'DELETE', "/actors/AliasA/{$this->id}")->getStatusCode());
        $afterDeactivation = $this->call($handler, 'PUT', "/actors/AliasB/{$this->id}/method/timers");
        self::assertSame(200, $afterDeactivation->getStatusCode(), (string) $afterDeactivation->getBody());
        self::assertSame(
            [
                "/v1.0/actors/AliasA/{$this->id}/timers/tick",
                "/v1.0/actors/AliasA/{$this->id}/timers/before",
                "/v1.0/actors/AliasA/{$this->id}/timers/after",
                "/v1.0/actors/AliasB/{$this->id}/timers/tick",
                "/v1.0/actors/AliasB/{$this->id}/timers/before",
                "/v1.0/actors/AliasB/{$this->id}/timers/after",
            ],
            $this->paths($stack),
            'sequential reuse after deactivation addresses AliasB',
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
                    self::assertNotSame($original, $clone, 'the factory cloned the instance');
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

    /** @return iterable<string, array{bool}> */
    public static function helperSetups(): iterable
    {
        yield 'with helpers the runtime set up' => [true];
        yield 'with helpers left uninitialized' => [false];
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
        $this->writeCache($alias, 'a');
        $this->writeCache($declared, 'd');
        $declaredActor = $runtime->resolveActor($declared, static fn(Actor $actor): mixed => $actor);
        $aliasActor = $runtime->resolveActor($alias, static fn(Actor $actor): mixed => $actor);
        self::assertNotSame($declaredActor, $aliasActor, 'each live activation holds its own cloned instance');
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'));
        self::assertSame(['value' => 'd'], $this->cachedState('HostedDeclared'));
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
        $config = new class(['AliasA' => HostedAliasActor::class], cacheClass: MemoryCache::class) extends ActorConfig {
            public bool $withdrawn = false;

            #[\Override]
            public function getActorClass(string $daprType): ?string
            {
                return $this->withdrawn ? null : parent::getActorClass($daprType);
            }
        };
        $handler = new DaprAppBuilder()
            ->actorConfig($config)
            ->httpClient($stack->client)
            ->build();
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
        $runtime->resolveActor(
            new ActorReference($this->id, 'AliasA'),
            static fn(): never => throw new \JsonException('the turn\'s own'),
        );
    }

    /** @return list<string> The path of each request the stack recorded, in order */
    private function paths(MockedHttpClientContainer $stack): array
    {
        return array_map(static fn(array $entry): string => $entry['request']->getUri()->getPath(), $stack->history);
    }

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
        ?LoggerInterface $logger = null,
    ): DaprAppHandler {
        $builder = new DaprAppBuilder()
            ->actorConfig(
                new ActorConfig(
                    $actors ?? ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class],
                    cacheClass: $cacheClass,
                ),
            )
            ->httpClient($stack->client);
        if ($logger !== null) {
            $builder = $builder->logger($logger);
        }

        return ($factory === null ? $builder : $builder->objectFactory($factory))->build();
    }

    /**
     * A runtime built with the four constructor arguments, so it has no `ActorHandler` of its own.
     *
     * @param array<string, class-string>|null $actors
     * @param ActorHandler|null $boundHandler Bound to `HostedAliasActor` helpers by the object factory, as by a container
     * @param bool $reuseInstances Whether the object factory hands one actor instance to every activation
     * @param bool $cloneInstances Whether the object factory hands every activation after the first a clone of the
     *                             first instance
     * @param class-string<\Dapr\Actors\Cache\CacheInterface> $cacheClass
     */
    private function runtime(
        MockedHttpClientContainer $stack,
        ?array $actors = null,
        ?ActorHandler $boundHandler = null,
        bool $reuseInstances = false,
        string $cacheClass = FileCache::class,
        LoggerInterface $logger = new NullLogger(),
        bool $cloneInstances = false,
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
        if ($reuseInstances || $cloneInstances) {
            $factory = new HostedReusingFactory($factory, $cloneInstances);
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
        bool $collisionInstances = false,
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
        if ($collisionInstances) {
            $factory = new HostedCollisionFactory($factory);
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
