<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Client\DaprClient;
use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\AppCallback\Internal\ObjectFactoryHandlerResolver;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\HostedActors\HostedAliasActor;
use Dapr\Tests\Fixtures\HostedActors\HostedBindingFactory;
use Dapr\Tests\Fixtures\HostedActors\HostedCollisionFactory;
use Dapr\Tests\Fixtures\HostedActors\HostedNumericActor;
use Dapr\Tests\Fixtures\HostedActors\HostedRecordingRuntime;
use Dapr\Tests\Fixtures\HostedActors\HostedReusingFactory;
use Dapr\Tests\Mocks\MockedHttpClientContainer;
use Fiber;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

abstract class HostedActorTestCase extends DaprTests
{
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
        HostedAliasActor::$whileActivating = null;
        HostedAliasActor::$whileDeactivating = null;
        HostedAliasActor::$betweenTimers = null;
        HostedAliasActor::$whileNaming = null;
        HostedNumericActor::$inTurn = null;
        $this->id = 'hosted-' . bin2hex(random_bytes(6));
        $this->plainId = (string) random_int(100_000_000, 999_999_999);
        $this->paddedId = '00' . $this->plainId;
    }

    #[\Override]
    protected function getHttpClientStack(
        array $responseQueue = [],
        array|null &$history = null,
    ): MockedHttpClientContainer {
        $stack = parent::getHttpClientStack($responseQueue, $history);
        $stack->client->withoutActorState = true;

        return $stack;
    }

    protected function refusal(Closure $call): ?\Dapr\Exceptions\Internal\ActorBusy
    {
        try {
            $call();
        } catch (\Dapr\Exceptions\Internal\ActorBusy $busy) {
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
     * @param array<string, class-string> $actors
     */
    protected function handler(
        MockedHttpClientContainer $stack,
        ?array $actors = null,
        ?ObjectFactory $factory = null,
        ?LoggerInterface $logger = null,
    ): DaprAppHandler {
        $builder = new DaprAppBuilder()
            ->actors(
                new ActorConfig(
                    $actors ?? ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class], keepActive: true),
            )
            ->daprClient(DaprClient::over($stack->client));
        if ($logger !== null) {
            $builder = $builder->logger($logger);
        }

        return ($factory === null ? $builder : $builder->objectFactory($factory))->build();
    }

    /**
     * @param array<string, class-string>|null $actors
     */
    protected function runtime(
        MockedHttpClientContainer $stack,
        ?array $actors = null,
        ?ActorHandler $boundHandler = null,
        bool $reuseInstances = false,
        LoggerInterface $logger = new NullLogger(),
        bool $cloneInstances = false,
    ): ActorRuntime {
        $config = new ActorConfig(
            $actors ?? ['AliasA' => HostedAliasActor::class, 'AliasB' => HostedAliasActor::class], keepActive: true);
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

        return new ActorRuntime($config, $factory, $logger, $this->getNewActorHandler($stack->client));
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
        $config = new ActorConfig($actors, keepActive: true);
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
                DaprClient::create(),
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
}
