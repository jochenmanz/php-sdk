<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Client\DaprClient;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Cache\FileCache;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasActor;
use Dapr\Tests\Fixtures\HostedActors\HostedFaultyFileCache;
use Dapr\Tests\Fixtures\HostedActors\HostedReusingFactory;
use Dapr\Tests\Fixtures\HostedActors\HostedScriptedLogger;
use Fiber;
use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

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

final class ActivationFailureTest extends HostedActorTestCase
{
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

        self::assertSame(["AliasA/{$this->id}"], $work, 'Override should run before the missing lookup');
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
        self::assertSame(['value' => 'a'], $this->cachedState('AliasA'), 'Existing holder should keep its cache');

        $followUp = $this->call($handler, 'PUT', "/actors/AliasA/{$this->id}/method/put", '"a2"');
        self::assertSame(200, $followUp->getStatusCode(), (string) $followUp->getBody());
        self::assertSame(1, HostedAliasActor::$activations, 'Existing activation should stay live');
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
        ], cacheClass: FileCache::class, keepActive: true);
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

    /** @return iterable<string, array{bool}> */
    public static function failedClearings(): iterable
    {
        yield 'clear succeeds, logging throws' => [false];
        yield 'clear fails, logging throws' => [true];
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
        self::assertSame('onActivation failed', $failure->getPrevious()?->getMessage(), 'Root error should be preserved');
        self::assertSame(1, HostedFaultyFileCache::$clearAttempts, 'Leftover cache should be cleared once');
        if ($clearingFails) {
            $record = array_find($logger->records, static fn(array $record): bool => $record['level'] === 'error');
            self::assertSame(['type' => 'AliasA', 'id' => $this->id], array_diff_key($record['context'] ?? [], ['message' => 0]));
            self::assertSame(['value' => 'stale'], $this->cachedState('AliasA'), 'Failed clear must not be retried immediately');
            $this->put($runtime, $reference, 'r');
            self::assertSame(2, HostedFaultyFileCache::$clearAttempts, 'dirty key cleared before next activation');
            self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));

            return;
        }
        self::assertSame([], $this->cacheFiles('AliasA'));
        $this->put($runtime, $reference, 'r');
        self::assertSame(['value' => 'r'], $this->cachedState('AliasA'));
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
            ->daprClient(DaprClient::over($stack->client))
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
        self::assertSame(0, HostedAliasActor::$activations, 'Nothing should be activated');
        self::assertSame([], $stack->history, 'No request should reach the sidecar');
    }

    public function testAJsonExceptionATurnThrowsIsNotMappedToNotFound(): void
    {
        $runtime = $this->runtime($this->getHttpClientStack([]));
        $called = false;

        try {
            $runtime->resolveActor(new ActorReference("\xFF", 'AliasA'), static function () use (&$called): void {
                $called = true;
            });
            self::fail('An invalid UTF-8 actor ID must raise NotFound');
        } catch (\Dapr\Exceptions\Http\NotFound) {
            self::assertFalse($called, 'Turn must not run');
        }

        $this->expectException(\JsonException::class);
        $runtime->resolveActor(
            new ActorReference($this->id, 'AliasA'),
            static fn(): never => throw new \JsonException('the turn\'s own'),
        );
    }
}
