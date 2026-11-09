<?php

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\IActor;
use Dapr\Actors\Reminder;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\exceptions\SaveStateFailure;
use Dapr\exceptions\Http\NotFound;
use DI\DependencyException;
use DI\NotFoundException;
use Fixtures\ActorClass;
use Fixtures\BrokenActorWithState;
use Fixtures\ITestActor;
use GuzzleHttp\Psr7\Response;
use JetBrains\PhpStorm\Pure;

require_once __DIR__ . '/DaprTests.php';

interface IMultiArgumentActor
{
    public function withTwoArguments(string $first, string $second): void;
}

interface INoArgumentPostActor
{
    #[\Dapr\Actors\Attributes\Post]
    public function write(): int;
}

class ActorTest extends DaprTests
{
    public function testActorProxyInvokesRemoteMethod(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '["ok"]')]);
        $proxy = (new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger()))
            ->get(ITestActor::class, 'id-1', 'TestActor');

        $this->assertSame(['ok'], $proxy->aFunction(['foo' => 'bar']));

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/actors/TestActor/id-1/method/aFunction', $request);
        $this->assertRequestBody('{"foo":"bar"}', $request);
    }

    public function testActorProxyUsesGetWithoutArguments(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: 'null')]);
        $proxy = (new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger()))
            ->get(ITestActor::class, 'id-1', 'TestActor');

        $proxy->emptyFunc();

        $this->assertRequestMethod('GET', $stack->history[0]['request']);
    }

    public function testActorProxyUsesPostForAnnotatedNoArgumentMutator(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '1')]);
        $proxy = (new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger()))
            ->get(INoArgumentPostActor::class, 'id-1', 'TestActor');

        self::assertSame(1, $proxy->write());
        $this->assertRequestMethod('POST', $stack->history[0]['request']);
    }

    public function testActorProxyRejectsUnknownMethod(): void
    {
        $stack = $this->getHttpClientStack([]);
        $proxy = (new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger()))
            ->get(ITestActor::class, 'id-1', 'TestActor');

        $this->expectException(\BadMethodCallException::class);
        $proxy->notOnInterface();
    }

    public function testActorProxyRejectsMethodsWithMultipleArguments(): void
    {
        $stack = $this->getHttpClientStack([]);
        $proxy = (new \Dapr\Actors\ActorProxy($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger()))
            ->get(IMultiArgumentActor::class, 'id-1', 'TestActor');

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Dapr actor calls support only one argument');
        $proxy->withTwoArguments('first', 'second');
    }

    public function testActorInvoke(): void
    {
        $id = uniqid();
        $this->registerActor('TestActor', ActorClass::class);
        $assert = $this->assertState(
            [
                ['upsert' => ['value', 'new value']],
            ],
            $id,
        );
        $runtime = $this->resolve(ActorRuntime::class);
        $result = $runtime->resolveActor(
            new ActorReference($id, 'TestActor'),
            fn($actor) => $runtime->doMethod($actor, 'aFunction', 'new value'),
        );
        $this->assertSame(['new value'], $result);
        $assert();
    }

    private function registerActor(string $name, string $implementation): void
    {
        $config = [$name => $implementation];
        $this->setOverride(
            ActorConfig::class,
            new class($config) extends ActorConfig {
                #[Pure]
                public function __construct(array $actors = [])
                {
                    parent::__construct($actors);
                }
            },
        );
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
        $stack = $this->getHttpClientStack([new Response(201)]);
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
        $id = uniqid();
        $this->registerActor('TestActor', ActorClass::class);
        $assert = $this->assertState(
            [
                ['upsert' => ['value', 'new value']],
            ],
            $id,
        );
        $runtime = $this->resolve(ActorRuntime::class);
        $result = $runtime->resolveActor(
            new ActorReference($id, 'TestActor'),
            fn($actor) => $runtime->doMethod($actor, 'aFunction', 'new value'),
        );
        $this->assertSame(['new value'], $result);
        $runtime->resolveActor(
            new ActorReference($id, 'TestActor'),
            fn($actor) => $runtime->deactivateActor($actor),
        );
        $assert();
    }

    public function testActivationHookRunsOncePerActorActivation(): void
    {
        class_exists(ActorClass::class);
        \Fixtures\ActivationCountingActor::$activationCount = 0;
        $this->registerActor('TestActor', \Fixtures\ActivationCountingActor::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $reference = new ActorReference('activation-test', 'TestActor');

        $first = $runtime->resolveActor($reference, fn($actor) => $actor);
        $second = $runtime->resolveActor($reference, fn($actor) => $actor);

        self::assertSame(1, \Fixtures\ActivationCountingActor::$activationCount);
        self::assertSame($first, $second);
        self::assertSame('ready', $second->initialized);

        $runtime->resolveActor($reference, fn($actor) => $runtime->deactivateActor($actor));
        $third = $runtime->resolveActor($reference, fn($actor) => $actor);

        self::assertSame(2, \Fixtures\ActivationCountingActor::$activationCount);
        self::assertNotSame($first, $third);
    }

    public function testFailedActorTurnDoesNotRetainDirtyInstance(): void
    {
        class_exists(ActorClass::class);
        $this->registerActor('TestActor', \Fixtures\ActivationCountingActor::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $reference = new ActorReference('failed-turn', 'TestActor');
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
        $runtime->resolveActor(
            new ActorReference('1', 'NonExistent'),
            fn($actor) => null,
        );
    }

    public function testActorNotInstantiable(): void
    {
        $this->setOverride(
            ActorConfig::class,
            new class() extends ActorConfig {
                #[Pure]
                public function __construct()
                {
                    parent::__construct(['BrokenActor' => \Fixtures\IBrokenActor::class]);
                }
            },
        );
        $runtime = $this->resolve(ActorRuntime::class);
        $this->expectException(NotFound::class);
        $runtime->resolveActor(
            new ActorReference('1', 'BrokenActor'),
            fn($actor) => null,
        );
    }

    public function testActorStateResolutionFailure(): void
    {
        $this->registerActor('BrokenState', BrokenActorWithState::class);
        $runtime = $this->resolve(ActorRuntime::class);
        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Actor could not be located');
        $runtime->resolveActor(
            new ActorReference('1', 'BrokenState'),
            fn($actor) => null,
        );
    }
}
