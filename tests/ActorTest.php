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

class ActorTest extends DaprTests
{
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
            fn($actor) => $runtime->deactivateActor($actor, 'TestActor'),
        );
        $assert();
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
