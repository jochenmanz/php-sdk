<?php

namespace Dapr\Tests\Actors;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Reminder;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\Tests\DaprTests;
use DI\DependencyException;
use DI\NotFoundException;
use Dapr\Tests\Fixtures\ActorClass;
use Dapr\Tests\Fixtures\BrokenActorWithState;
use Dapr\Tests\Fixtures\ITestActor;
use GuzzleHttp\Psr7\Response;
use JetBrains\PhpStorm\Pure;
use ReflectionClass;

interface IMultiArgumentActor
{
    public function withTwoArguments(string $first, string $second): void;
}

interface INoArgumentPostActor
{
    #[\Dapr\Actors\Attributes\Post]
    public function write(): int;
}

interface IFullActor extends Actor
{
    public function count(?int $by = null): int;

    public function same(): self;

    public function reset(): void;
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface ActorTestNullableApi
{
    public function set(?string $value): string;

    public function bare(string $value = 'bare'): string;
}

class ActorTestNullableActor extends \Dapr\Actors\AbstractActor implements ActorTestNullableApi
{
    public function getType(): string
    {
        return 'NullableArg';
    }

    public function set(?string $value): string
    {
        return $value === null ? 'null received' : $value;
    }

    public function bare(string $value = 'bare'): string
    {
        return $value;
    }
}

enum ActorTestStage: string
{
    case Ready = 'ready';
}

interface ActorTestTypedApi
{
    public function stage(): ActorTestStage;

    public function since(): \DateTimeInterface;

    public function tag(string ...$tags): void;
}

class ActorTest extends DaprTests
{
    #[\PHPUnit\Framework\Attributes\TestWith(['', 'TestActor', 'read'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['actor', '.', 'read'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['actor', 'TestActor', '..'])]
    public function testActorPathRejectsReservedSegmentsBeforeTransport(string $id, string $type, string $name): void
    {
        $transport = $this->createMock(\Dapr\Client\Transport\SidecarTransport::class);
        $transport->expects(self::never())->method('request');

        $this->expectException(\InvalidArgumentException::class);
        new ActorHandler($transport)->invoke('GET', new ActorReference($id, $type), $name);
    }

    public function testActorPathPreservesThreeDots(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '[]')]);
        $client = new \GuzzleHttp\Client(['handler' => $stack->handlerStack, 'base_uri' => 'http://localhost:3500']);
        $this->getNewActorHandler($client)->invoke('GET', new ActorReference('...', '...'), '...');

        $this->assertRequestUri('/v1.0/actors/.../.../method/...', $stack->history[0]['request']);
    }

    /** @var list<string> */
    private array $ownedActorIds = [];

    private function actorId(): string
    {
        $id = bin2hex(random_bytes(8));
        $this->ownedActorIds[] = $id;
        return $id;
    }

    #[\Override]
    public function tearDown(): void
    {
        foreach ($this->ownedActorIds as $id) {
            $cache = new \Dapr\Actors\Cache\FileCache(new ActorReference($id, 'TestActor'), 'cleanup');
            $cache->clearActor('TestActor', $id);
        }
        parent::tearDown();
    }

    public function testActorProxyImplementsTheInterface(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '["ok"]')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(
            ITestActor::class,
            'id-1',
            'TestActor',
        );

        self::assertInstanceOf(ITestActor::class, $proxy);
        $typed = static fn(ITestActor $actor): array => $actor->aFunction(['foo' => 'bar']);
        self::assertSame(['ok'], $typed($proxy));
        self::assertSame(
            \get_class($proxy),
            \get_class(new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(
                ITestActor::class,
                'id-2',
                'TestActor',
            )),
        );
    }

    public function testAnEmptyAnswerToAnActorCallIsNull(): void
    {
        $stack = $this->getHttpClientStack([new Response(200), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $actor = new ActorReference('id', 'GoActor');

        self::assertNull($handler->invoke('POST', $actor, 'reset', ['x' => 1]));
        self::assertNull($handler->invoke('GET', $actor, 'touch'));
    }

    public function testActorProxyHydratesABackedEnumAndRefusesAVariadicCall(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '"ready"'),
            new Response(200, body: '"2026-01-02T03:04:05+00:00"'),
        ]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(
            ActorTestTypedApi::class,
            'id-1',
            'Typed',
        );

        self::assertSame(ActorTestStage::Ready, $proxy->stage());
        self::assertSame('2026-01-02', $proxy->since()->format('Y-m-d'));
        $this->expectException(\BadMethodCallException::class);
        $proxy->tag('a', 'b');
    }

    public function testActorProxyImplementsActorInterfaces(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '3'), new Response(200, body: 'null')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(
            IFullActor::class,
            'id-1',
            'Full',
        );

        self::assertSame('id-1', $proxy->getId());
        self::assertSame('Full', $proxy->getType());
        self::assertSame(3, $proxy->count(2));
        $this->assertRequestBody('2', $stack->history[0]['request']);
        $proxy->reset();
        $this->assertRequestUri('/v1.0/actors/Full/id-1/method/reset', $stack->history[1]['request']);

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('onActivation() is called by the actor runtime');
        $proxy->onActivation();
    }

    public function testProxyClassesAreCachedFilesNotEval(): void
    {
        $dir = self::proxyTestDirectory();
        $mask = umask(0o022);
        try {
            $files = \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $dir);

            self::assertCount(1, $files);
            self::assertFileExists($files[0]);
            self::assertSame(0o755, fileperms($dir) & 0o777);
            self::assertSame(0o644, fileperms($files[0]) & 0o777);
            self::assertStringStartsWith("<?php\n\ndeclare(strict_types=1);", (string) file_get_contents($files[0]));
            self::assertSame($files, \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $dir));
        } finally {
            umask($mask);
            array_map(unlink(...), glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testProxyWarmupRejectsAnUnsafeCacheFile(): void
    {
        $directory = self::proxyTestDirectory();
        [$file] = \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $directory);
        try {
            chmod($file, 0o666);
            $this->expectException(\RuntimeException::class);
            \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $directory);
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function testProxyWarmupAcceptsEquivalentDirectorySpellings(): void
    {
        $directory = self::proxyTestDirectory();
        mkdir($directory);
        try {
            [$file] = \Dapr\Actors\Internal\ProxyClass::warm(
                [IFullActor::class],
                $directory . '/./../' . basename($directory) . '//cache',
            );

            self::assertFileExists($file);
            self::assertSame($directory . '/cache', realpath(dirname($file)));
        } finally {
            array_map(unlink(...), glob($directory . '/cache/*') ?: []);
            if (is_dir($directory . '/cache')) {
                rmdir($directory . '/cache');
            }
            rmdir($directory);
        }
    }

    public function testProxyWarmupRejectsASymlinkBeforeAParentComponent(): void
    {
        $directory = self::proxyTestDirectory();
        mkdir($directory . '/target', 0o755, true);
        mkdir($directory . '/cache');
        symlink($directory . '/target', $directory . '/alias');
        try {
            $this->expectException(\RuntimeException::class);
            \Dapr\Actors\Internal\ProxyClass::warm([IFullActor::class], $directory . '/alias/../cache');
        } finally {
            unlink($directory . '/alias');
            rmdir($directory . '/cache');
            rmdir($directory . '/target');
            rmdir($directory);
        }
    }

    public function testProxyWarmupCreatesAnAliasedDefaultDirectoryWithPrivatePermissions(): void
    {
        $directory = self::proxyTestDirectory();
        mkdir($directory);
        $script = <<<'PHP'
            require $argv[1];
            interface DefaultCacheActor extends \Dapr\Actors\Actor {}
            $directory = \Dapr\Actors\Internal\ProxyCache::defaultDirectory();
            $alias = dirname($directory) . '/./' . basename($directory);
            [$aliased] = \Dapr\Actors\Internal\ProxyClass::warm([DefaultCacheActor::class], $alias);
            [$canonical] = \Dapr\Actors\Internal\ProxyClass::warm([DefaultCacheActor::class], $directory);
            exit((fileperms($directory) & 0777) === 0700 && realpath($aliased) === realpath($canonical) ? 0 : 1);
            PHP;
        try {
            $command =
                escapeshellarg(PHP_BINARY)
                . ' -d '
                . escapeshellarg('sys_temp_dir=' . $directory)
                . ' -r '
                . escapeshellarg($script)
                . ' '
                . escapeshellarg(dirname(__DIR__, 2) . '/vendor/autoload.php')
                . ' 2>&1';
            exec($command, $output, $status);

            self::assertSame(0, $status, implode("\n", $output));
        } finally {
            foreach (glob($directory . '/dapr-actor-proxies-*', GLOB_ONLYDIR) ?: [] as $cache) {
                array_map(unlink(...), glob($cache . '/*') ?: []);
                rmdir($cache);
            }
            rmdir($directory);
        }
    }

    private static function proxyTestDirectory(): string
    {
        $temporary = realpath(sys_get_temp_dir());
        self::assertIsString($temporary);
        return $temporary . '/dapr-proxy-test-' . bin2hex(random_bytes(8));
    }

    public function testTheProxyCacheKeyFollowsTheInterfaceContentsNotItsTimestamp(): void
    {
        $file = sys_get_temp_dir() . '/dapr-proxy-iface-' . bin2hex(random_bytes(4)) . '.php';
        $name = 'IProxyVersioned' . bin2hex(random_bytes(4));
        try {
            file_put_contents($file, "<?php interface {$name} { public function a(): int; }");
            touch($file, 1_700_000_000);
            require $file;
            $reflection = new \ReflectionClass($name);
            $before = \Dapr\Actors\Internal\ProxyCache::version($reflection, '1');

            file_put_contents($file, "<?php interface {$name} { public function a(): int; public function b(): int; }");
            touch($file, 1_700_000_000);
            clearstatcache();

            self::assertNotSame($before, \Dapr\Actors\Internal\ProxyCache::version($reflection, '1'));
            self::assertNotSame($before, \Dapr\Actors\Internal\ProxyCache::version($reflection, '2'));
        } finally {
            @unlink($file);
        }
    }

    public function testAnUnwritableProxyDirectoryGivesWayToThePrivateOne(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'not-a-dir');
        try {
            $class = \Dapr\Actors\Internal\ProxyClass::for(IMultiArgumentActor::class, $file . '/proxies');
            self::assertSame(
                \Dapr\Actors\Internal\ProxyCache::defaultDirectory(),
                dirname((string) new ReflectionClass($class)->getFileName()),
            );
        } finally {
            unlink($file);
        }
    }

    public function testTheActorTypeDefaultsToTheInterfaceName(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '3')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client))->get(IFullActor::class, 'id-1');

        self::assertSame('FullActor', $proxy->getType());
        $proxy->count(1);
        $this->assertRequestUri('/v1.0/actors/FullActor/id-1/method/count', $stack->history[0]['request']);
    }

    public function testActorProxyRejectsAClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('it is not an interface');
        new \Dapr\Actors\ActorProxy($this->getNewActorHandler($this->getHttpClientStack([])->client))->get(
            ActorClass::class,
            'id-1',
            'TestActor',
        );
    }

    public function testActorProxyInvokesRemoteMethod(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '["ok"]')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            ITestActor::class,
            'id-1',
            'TestActor',
        );

        $this->assertSame(['ok'], $proxy->aFunction(['foo' => 'bar']));

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/actors/TestActor/id-1/method/aFunction', $request);
        $this->assertRequestBody('{"foo":"bar"}', $request);
    }

    public function testActorProxyUsesGetWithoutArguments(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: 'null')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            ITestActor::class,
            'id-1',
            'TestActor',
        );

        $proxy->emptyFunc();

        $this->assertRequestMethod('GET', $stack->history[0]['request']);
    }

    public function testActorProxyUsesPostForAnnotatedNoArgumentMutator(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '1')]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            INoArgumentPostActor::class,
            'id-1',
            'TestActor',
        );

        self::assertSame(1, $proxy->write());
        $this->assertRequestMethod('POST', $stack->history[0]['request']);
    }

    public function testActorProxyRejectsUnknownMethod(): void
    {
        $stack = $this->getHttpClientStack([]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            ITestActor::class,
            'id-1',
            'TestActor',
        );

        $this->expectException(\BadMethodCallException::class);
        $proxy->notOnInterface();
    }

    public function testActorProxyRejectsMethodsWithMultipleArguments(): void
    {
        $stack = $this->getHttpClientStack([]);
        $proxy = new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger())->get(
            IMultiArgumentActor::class,
            'id-1',
            'TestActor',
        );

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Dapr actor calls support only one argument');
        $proxy->withTwoArguments('first', 'second');
    }

    public function testActorInvoke(): void
    {
        $id = $this->actorId();
        $this->registerActor('TestActor', ActorClass::class);
        $assert = $this->assertState(
            [
                ['upsert' => ['value', 'new value']],
            ],
            $id,
        );
        $runtime = $this->resolve(ActorRuntime::class);
        $result = $runtime->resolveActor(new ActorReference($id, 'TestActor'), fn($actor) => $runtime->doMethod(
            $actor,
            'aFunction',
            'new value',
        ));
        $this->assertSame(['new value'], $result);
        $assert();
    }

    private function registerActor(string $name, string $implementation, bool $keepActive = false): void
    {
        $config = [$name => $implementation];
        $this->setOverride(ActorConfig::class, new class($config, $keepActive) extends ActorConfig {
            #[Pure]
            public function __construct(array $actors = [], bool $keepActive = false)
            {
                parent::__construct($actors, keepActive: $keepActive);
            }
        });
    }

    private function assertState(array $transactions, string $id): callable
    {
        $return = [];
        foreach ($transactions as $transaction) {
            foreach ($transaction as $operation => $transform) {
                [$key, $value] = $transform;
                $return[] = [
                    'operation' => $operation,
                    'request' => [
                        'key' => $key,
                        'value' => $value,
                    ],
                ];
            }
        }
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $this->setOverride(ActorHandler::class, $handler);

        return function () use ($stack, $id, $return) {
            $request = $this->getLastRequest($stack);
            $this->assertRequestUri("/v1.0/actors/TestActor/$id/state", $request);
            $this->assertRequestBody(json_encode($return), $request);
        };
    }

    public function testActorRuntime(): void
    {
        $id = $this->actorId();
        $this->registerActor('TestActor', ActorClass::class);
        $assert = $this->assertState(
            [
                ['upsert' => ['value', 'new value']],
            ],
            $id,
        );
        $runtime = $this->resolve(ActorRuntime::class);
        $result = $runtime->resolveActor(new ActorReference($id, 'TestActor'), fn($actor) => $runtime->doMethod(
            $actor,
            'aFunction',
            'new value',
        ));
        $this->assertSame(['new value'], $result);
        $runtime->resolveActor(new ActorReference($id, 'TestActor'), fn($actor) => $runtime->deactivateActor($actor));
        $assert();
    }

    public function testANullArgumentReachesARequiredNullableParameter(): void
    {
        $id = $this->actorId();
        $this->registerActor('NullableArg', ActorTestNullableActor::class);
        $runtime = $this->resolve(ActorRuntime::class);

        $result = $runtime->resolveActor(
            new ActorReference($id, 'NullableArg'),
            static fn($actor) => [$runtime->doMethod($actor, 'set', null), $runtime->doMethod($actor, 'bare', null)],
        );

        $this->assertSame(['null received', 'bare'], $result);
    }

    public function testActivationHookRunsOncePerActorActivation(): void
    {
        class_exists(ActorClass::class);
        \Dapr\Tests\Fixtures\ActivationCountingActor::$activationCount = 0;
        $this->registerActor('TestActor', \Dapr\Tests\Fixtures\ActivationCountingActor::class, keepActive: true);
        $runtime = $this->resolve(ActorRuntime::class);
        $reference = new ActorReference($this->actorId(), 'TestActor');

        $first = $runtime->resolveActor($reference, fn($actor) => $actor);
        $second = $runtime->resolveActor($reference, fn($actor) => $actor);

        self::assertSame(1, \Dapr\Tests\Fixtures\ActivationCountingActor::$activationCount);
        self::assertSame($first, $second);
        self::assertSame('ready', $second->initialized);

        $runtime->resolveActor($reference, fn($actor) => $runtime->deactivateActor($actor));
        $third = $runtime->resolveActor($reference, fn($actor) => $actor);

        self::assertSame(2, \Dapr\Tests\Fixtures\ActivationCountingActor::$activationCount);
        self::assertNotSame($first, $third);
    }

    public function testFailedActorTurnDoesNotRetainDirtyInstance(): void
    {
        class_exists(ActorClass::class);
        $this->registerActor('TestActor', \Dapr\Tests\Fixtures\ActivationCountingActor::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $reference = new ActorReference($this->actorId(), 'TestActor');
        $first = $runtime->resolveActor($reference, fn($actor) => $actor);
        try {
            $runtime->resolveActor($reference, static function ($actor): void {
                $actor->initialized = 'dirty';
                throw new \RuntimeException('failed turn');
            });
            self::fail('Actor failure must propagate');
        } catch (\RuntimeException $exception) {
            self::assertSame('failed turn', $exception->getMessage());
        }
        $replacement = $runtime->resolveActor($reference, fn($actor) => $actor);
        self::assertNotSame($first, $replacement);
        self::assertSame('ready', $replacement->initialized);
    }

    public function testActorNotFound(): void
    {
        $this->registerActor('TestActor', ActorClass::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $this->expectException(NotFound::class);
        $runtime->resolveActor(new ActorReference('1', 'NonExistent'), fn($actor) => null);
    }

    public function testActorNotInstantiable(): void
    {
        // An interface is rejected when the config is built, so it never reaches a call as NotFound.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is an interface');
        new ActorConfig(['BrokenActor' => \Dapr\Tests\Fixtures\IBrokenActor::class]);
    }

    public function testActorStateResolutionFailure(): void
    {
        $this->registerActor('BrokenState', BrokenActorWithState::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Actor could not be located');
        $runtime->resolveActor(new ActorReference('1', 'BrokenState'), fn($actor) => null);
    }
}
