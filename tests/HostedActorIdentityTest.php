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
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Mocks\MockedHttpClientContainer;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/DaprTests.php';

final class HostedAliasState extends ActorState
{
    public ?string $value = null;
}

/** One class registered under two Dapr types. Its declared type is neither of them. */
final class HostedAliasActor extends AbstractActor
{
    public static bool $timerOnActivation = false;
    public static bool $writeOnDeactivation = false;

    public function __construct(
        string $id,
        private HostedAliasState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'HostedDeclared';
    }

    #[\Override]
    public function onActivation(): void
    {
        if (self::$timerOnActivation) {
            $this->createTimer(new Timer('tick', new DateInterval('PT1S'), new DateInterval('PT1M'), 'put'));
        }
    }

    #[\Override]
    public function onDeactivation(): void
    {
        if (self::$writeOnDeactivation) {
            $this->state->value = 'goodbye';
        }
    }

    public function put(string $value): void
    {
        $this->state->value = $value;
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

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();
        HostedAliasActor::$timerOnActivation = false;
        HostedAliasActor::$writeOnDeactivation = false;
        HostedOwnInitActor::$inits = 0;
        // Every test owns its actor id, so the file cache entries it creates and removes are its own.
        $this->id = 'hosted-' . bin2hex(random_bytes(6));
    }

    #[\Override]
    public function tearDown(): void
    {
        foreach ($this->cacheDirectories as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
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

        $runtime->deactivateActor($actor, 'AliasA');

        self::assertSame([], $this->cacheFiles('AliasA'));
        self::assertSame(['value' => 'b'], $this->cachedState('AliasB'));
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
    private function handler(MockedHttpClientContainer $stack, string $cacheClass, ?array $actors = null): DaprAppHandler
    {
        return new DaprAppBuilder()
            ->actorConfig(new ActorConfig(
                $actors ?? ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class],
                cacheClass: $cacheClass,
            ))
            ->httpClient($stack->client)
            ->build();
    }

    private function runtime(MockedHttpClientContainer $stack): ActorRuntime
    {
        $logger = new NullLogger();
        $config = new ActorConfig(
            ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class],
            cacheClass: FileCache::class,
        );
        $factory = new ConstructorObjectFactory([
            ActorHandler::class => $this->getNewActorHandler($stack->client),
            LoggerInterface::class => $logger,
        ]);

        return new ActorRuntime($config, new ActorStateManager($config, $factory, $logger), $factory, $logger);
    }

    private function call(DaprAppHandler $handler, string $method, string $path, string $body = ''): \Psr\Http\Message\ResponseInterface
    {
        return $handler->handle(new ServerRequest($method, $path, ['Content-Type' => 'application/json'], $body));
    }

    private function cacheDirectory(string $actorType): string
    {
        $directory = sys_get_temp_dir()
        . '/actor-cache/'
        . hash('sha256', $actorType)
        . '/'
        . hash('sha256', $this->id);
        if (!in_array($directory, $this->cacheDirectories, true)) {
            $this->cacheDirectories[] = $directory;
        }

        return $directory;
    }

    /** @return list<string> */
    private function cacheFiles(string $actorType): array
    {
        return glob($this->cacheDirectory($actorType) . '/*.actor') ?: [];
    }

    private function cachedState(string $actorType): mixed
    {
        $files = $this->cacheFiles($actorType);
        self::assertCount(1, $files);

        return json_decode((string) file_get_contents($files[0]), true);
    }
}
