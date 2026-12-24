<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BinaryStoreHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SearchHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\VectorHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Client\Internal\Transport\GrpcTransport;
use Dapr\Client\Internal\Transport\RpcTransport;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Calls the sidecar, with one property per building block. Each is created when it is used for the first time: most
 * requests need one or two of them, and with PHP-FPM every request would load and create all.
 */
// @mago-expect lint:too-many-properties — one per building block
final class DaprClient
{
    /**
     * @internal use {@see create()}; only the framework bridges call this directly
     *
     * @param \Closure(class-string): object $create creates the handler of the given class
     * @param ReentrancyTokenContext $reentrancy the one that the actor handler sends; the app handler fills it
     */
    public function __construct(
        private readonly \Closure $create,
        /** @internal */
        public readonly ReentrancyTokenContext $reentrancy,
    ) {}

    /**
     * @param ?SidecarConfig $sidecar where the sidecar is; omit it to read the `DAPR_*` environment variables
     * @param ?LoggerInterface $logger gets one debug line per HTTP call to the sidecar
     * @param ?float $timeout total call timeout in seconds (`null` for no limit)
     * @param float $connectTimeout seconds to wait for the connection (`0` for 300)
     * @param int $retries retry count for idempotent calls (GET, PUT, DELETE, HEAD, OPTIONS) on missing response or
     *                     `503` with exponential backoff. POST and PATCH are never retried. Deletes carrying an
     *                     ETag are retried only on `503`
     *
     * @throws \InvalidArgumentException when a timeout is negative, not finite or shorter than a millisecond
     */
    public static function create(
        ?SidecarConfig $sidecar = null,
        ?LoggerInterface $logger = null,
        ?float $timeout = CurlTransport::DEFAULT_TIMEOUT,
        float $connectTimeout = CurlTransport::DEFAULT_CONNECT_TIMEOUT,
        int $retries = 0,
    ): self {
        $sidecar ??= SidecarConfig::fromEnvironment();
        CurlTransport::milliseconds($timeout ?? 0.0);
        CurlTransport::milliseconds($connectTimeout);
        // Many requests of an app never call the sidecar: PHP runs the constructor on first use.
        /** @var CurlTransport $transport */
        $transport = new \ReflectionClass(CurlTransport::class)->newLazyGhost(
            static fn(CurlTransport $new) => $new->__construct($sidecar, $timeout, $connectTimeout, $logger, $retries),
        );

        return self::over($transport, new GrpcTransport($sidecar, $timeout, $connectTimeout), $logger);
    }

    /**
     * @internal {@see create()} and `FakeSidecar::client()` give applications a client
     *
     * @param ?RpcTransport $rpc for the few operations without an HTTP API; omit it to read the environment
     */
    public static function over(
        SidecarTransport $transport,
        ?RpcTransport $rpc = null,
        ?LoggerInterface $logger = null,
        ReentrancyTokenContext $reentrancy = new ReentrancyTokenContext(),
    ): self {
        $rpc ??= new GrpcTransport(SidecarConfig::fromEnvironment());

        return new self(
            static fn(string $handler): object => match ($handler) {
                ActorHandler::class => new ActorHandler($transport, $reentrancy, $rpc),
                SidecarHandler::class => new SidecarHandler($transport, logger: $logger ?? new NullLogger()),
                JobsHandler::class => new JobsHandler($transport, $rpc),
                WorkflowHandler::class => new WorkflowHandler($transport, $rpc),
                // @mago-expect analysis:unknown-class-instantiation — handler() asks only for the classes of the properties
                default => new $handler($transport),
            },
            $reentrancy,
        );
    }

    public private(set) StateHandler $state {
        get => $this->state ??= $this->handler(StateHandler::class);
    }

    public private(set) ActorHandler $actor {
        get => $this->actor ??= $this->handler(ActorHandler::class);
    }

    public private(set) PubSubHandler $pubsub {
        get => $this->pubsub ??= $this->handler(PubSubHandler::class);
    }

    public private(set) SecretsHandler $secret {
        get => $this->secret ??= $this->handler(SecretsHandler::class);
    }

    public private(set) BindingHandler $binding {
        get => $this->binding ??= $this->handler(BindingHandler::class);
    }

    public private(set) InvokeHandler $invoke {
        get => $this->invoke ??= $this->handler(InvokeHandler::class);
    }

    public private(set) SidecarHandler $sidecar {
        get => $this->sidecar ??= $this->handler(SidecarHandler::class);
    }

    public private(set) WorkflowHandler $workflow {
        get => $this->workflow ??= $this->handler(WorkflowHandler::class);
    }

    public private(set) ConfigurationHandler $configuration {
        get => $this->configuration ??= $this->handler(ConfigurationHandler::class);
    }

    public private(set) LockHandler $lock {
        get => $this->lock ??= $this->handler(LockHandler::class);
    }

    public private(set) MetadataHandler $metadata {
        get => $this->metadata ??= $this->handler(MetadataHandler::class);
    }

    public private(set) JobsHandler $jobs {
        get => $this->jobs ??= $this->handler(JobsHandler::class);
    }

    public private(set) CryptoHandler $crypto {
        get => $this->crypto ??= $this->handler(CryptoHandler::class);
    }

    public private(set) ConversationHandler $conversation {
        get => $this->conversation ??= $this->handler(ConversationHandler::class);
    }

    public private(set) BinaryStoreHandler $binaryStore {
        get => $this->binaryStore ??= $this->handler(BinaryStoreHandler::class);
    }

    public private(set) SearchHandler $search {
        get => $this->search ??= $this->handler(SearchHandler::class);
    }

    public private(set) VectorHandler $vector {
        get => $this->vector ??= $this->handler(VectorHandler::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function handler(string $class): object
    {
        /** @var T */
        return ($this->create)($class);
    }
}
