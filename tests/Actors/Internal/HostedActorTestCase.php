<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Client\DaprClient;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Cache\FileCache;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\AppCallback\Internal\ObjectFactoryHandlerResolver;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasActor;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasState;
use Dapr\Tests\Fixtures\HostedActors\HostedBindingFactory;
use Dapr\Tests\Fixtures\HostedActors\HostedCollisionFactory;
use Dapr\Tests\Fixtures\HostedActors\HostedFaultyFileCache;
use Dapr\Tests\Fixtures\HostedActors\HostedNumericActor;
use Dapr\Tests\Fixtures\HostedActors\HostedOverriddenInitActor;
use Dapr\Tests\Fixtures\HostedActors\HostedOwnInitActor;
use Dapr\Tests\Fixtures\HostedActors\HostedRecordingRuntime;
use Dapr\Tests\Fixtures\HostedActors\HostedReusingFactory;
use Dapr\Tests\Fixtures\HostedActors\HostedSuspendingFileCache;
use Dapr\Tests\Mocks\MockedHttpClientContainer;
use Fiber;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

abstract class HostedActorTestCase extends DaprTests
{
    /** @var list<string> */
    protected array $cacheDirectories = [];

    protected string $id;

    protected string $paddedId;

    protected string $plainId;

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

    /**
     * @return array{Fiber, Fiber} The deactivation and the activation, both waiting
     */
    protected function failingActivationWithUnheldDeactivation(ActorRuntime $runtime, ActorReference $reference): array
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

    protected function refusal(Closure $call): ?\Dapr\Exceptions\Http\ActorBusy
    {
        try {
            $call();
        } catch (\Dapr\Exceptions\Http\ActorBusy $busy) {
            return $busy;
        }

        return null;
    }

    protected static function waitingSidecar(Response $response): Closure
    {
        return static function () use ($response): Response {
            Fiber::suspend();

            return $response;
        };
    }

    /** @return list<string> The path of each request the stack recorded, in order */
    protected function paths(MockedHttpClientContainer $stack): array
    {
        return array_map(static fn(array $entry): string => $entry['request']->getUri()->getPath(), $stack->history);
    }

    /**
     * @param class-string<\Dapr\Actors\Cache\CacheInterface> $cacheClass
     * @param array<string, class-string> $actors
     */
    protected function handler(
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
                    cacheClass: $cacheClass, keepActive: true),
            )
            ->daprClient(DaprClient::over($stack->client));
        if ($logger !== null) {
            $builder = $builder->logger($logger);
        }

        return ($factory === null ? $builder : $builder->objectFactory($factory))->build();
    }

    /**
     * @param array<string, class-string>|null $actors
     * @param class-string<\Dapr\Actors\Cache\CacheInterface> $cacheClass
     */
    protected function runtime(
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
            cacheClass: $cacheClass, keepActive: true);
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
     * @param array<string, class-string> $actors
     *
     * @return array{HostedRecordingRuntime, DaprAppHandler}
     */
    protected function recordingHost(
        MockedHttpClientContainer $stack,
        array $actors,
        bool $reuseInstances = false,
        bool $cloneInstances = false,
        LoggerInterface $logger = new NullLogger(),
        bool $collisionInstances = false,
    ): array {
        $config = new ActorConfig($actors, cacheClass: FileCache::class, keepActive: true);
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

        return [
            $runtime,
            new DaprAppHandler(
                $runtime,
                $config,
                new HealthCheck(),
                $logger,
                new AppCallbacks(),
                new ObjectFactoryHandlerResolver($factory),
                new ReentrancyTokenContext(),
            ),
        ];
    }

    protected function put(ActorRuntime $runtime, ActorReference $reference, string $value): Actor
    {
        return $runtime->resolveActor($reference, static function (Actor $actor) use ($runtime, $value): Actor {
            $runtime->doMethod($actor, 'put', $value);

            return $actor;
        });
    }

    protected function call(
        DaprAppHandler $handler,
        string $method,
        string $path,
        string $body = '',
    ): \Psr\Http\Message\ResponseInterface {
        return $handler->handle(new ServerRequest($method, $path, ['Content-Type' => 'application/json'], $body));
    }

    protected function cacheDirectory(string $actorType, string $id): string
    {
        return sys_get_temp_dir() . '/actor-cache/' . hash('sha256', $actorType) . '/' . hash('sha256', $id);
    }

    /** @return list<string> */
    protected function cacheFiles(string $actorType, ?string $id = null): array
    {
        $directory = $this->cacheDirectory($actorType, $id ?? $this->id);
        self::assertContains($directory, $this->cacheDirectories, 'tearDown() removes this cache directory');

        return glob($directory . '/*.actor') ?: [];
    }

    protected function writeCache(ActorReference $reference, string $value): void
    {
        $cache = new FileCache($reference, HostedAliasState::class);
        $cache->setKey('value', $value);
        $cache->flushCache();
        self::assertSame(['value' => $value], $this->cachedState($reference->getActorType(), $reference->getActorId()));
    }

    protected function cachedState(string $actorType, ?string $id = null): mixed
    {
        $files = $this->cacheFiles($actorType, $id);
        self::assertCount(1, $files);

        return json_decode((string) file_get_contents($files[0]), true);
    }
}
