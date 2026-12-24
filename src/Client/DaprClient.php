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
    /** @var array<class-string, object> */
    private array $handlers = [];

    /**
     * @param \Closure(class-string): object $create creates the handler of the given class
     */
    private function __construct(
        private readonly \Closure $create,
        /** @internal the token that the actor handler sends; the app handler fills it */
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
     * @param LoggerInterface|(\Closure(): ?LoggerInterface)|null $logger as a closure, it is created when it is needed: a
     *                                                                    logger may use the client itself
     */
    public static function over(
        SidecarTransport $transport,
        ?RpcTransport $rpc = null,
        LoggerInterface|\Closure|null $logger = null,
        ReentrancyTokenContext $reentrancy = new ReentrancyTokenContext(),
    ): self {
        $rpc ??= new GrpcTransport(SidecarConfig::fromEnvironment());

        return new self(
            static fn(string $handler): object => match ($handler) {
                ActorHandler::class => new ActorHandler($transport, $reentrancy, $rpc),
                SidecarHandler::class => new SidecarHandler(
                    $transport,
                    ($logger instanceof \Closure ? $logger() : $logger) ?? new NullLogger(),
                ),
                JobsHandler::class => new JobsHandler($transport, $rpc),
                WorkflowHandler::class => new WorkflowHandler($transport, $rpc),
                // @mago-expect analysis:unknown-class-instantiation — handler() asks only for the classes of the properties
                default => new $handler($transport),
            },
            $reentrancy,
        );
    }

    public StateHandler $state {
        get => $this->handler(StateHandler::class);
    }

    public ActorHandler $actor {
        get => $this->handler(ActorHandler::class);
    }

    public PubSubHandler $pubsub {
        get => $this->handler(PubSubHandler::class);
    }

    public SecretsHandler $secret {
        get => $this->handler(SecretsHandler::class);
    }

    public BindingHandler $binding {
        get => $this->handler(BindingHandler::class);
    }

    public InvokeHandler $invoke {
        get => $this->handler(InvokeHandler::class);
    }

    public SidecarHandler $sidecar {
        get => $this->handler(SidecarHandler::class);
    }

    public WorkflowHandler $workflow {
        get => $this->handler(WorkflowHandler::class);
    }

    public ConfigurationHandler $configuration {
        get => $this->handler(ConfigurationHandler::class);
    }

    /** @experimental an alpha API of Dapr, which may change in any version */
    public LockHandler $lock {
        get => $this->handler(LockHandler::class);
    }

    public MetadataHandler $metadata {
        get => $this->handler(MetadataHandler::class);
    }

    public JobsHandler $jobs {
        get => $this->handler(JobsHandler::class);
    }

    /** @experimental an alpha API of Dapr, which may change in any version */
    public CryptoHandler $crypto {
        get => $this->handler(CryptoHandler::class);
    }

    /** @experimental an alpha API of Dapr, which may change in any version */
    public ConversationHandler $conversation {
        get => $this->handler(ConversationHandler::class);
    }

    /** @experimental an alpha API of Dapr, which may change in any version */
    public BinaryStoreHandler $binaryStore {
        get => $this->handler(BinaryStoreHandler::class);
    }

    /** @experimental an alpha API of Dapr, which may change in any version */
    public SearchHandler $search {
        get => $this->handler(SearchHandler::class);
    }

    /** @experimental an alpha API of Dapr, which may change in any version */
    public VectorHandler $vector {
        get => $this->handler(VectorHandler::class);
    }

    /**
     * @internal the framework bridges offer each handler as a service of its own
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function handler(string $class): object
    {
        /** @var T */
        return $this->handlers[$class] ??= ($this->create)($class);
    }
}
