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
use Dapr\Client\Internal\LazyClient;
use Dapr\Client\Transport\CurlTransport;
use Dapr\Client\Transport\GrpcTransport;
use Dapr\Client\Transport\RpcTransport;
use Dapr\Client\Transport\SidecarTransport;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// @mago-expect lint:excessive-parameter-list — DaprClient facade composes all building blocks by design
class DaprClient
{
    /**
     * For dependency injection containers, which build the handlers themselves; anywhere else, use {@see create()}.
     * Pass the handlers by name: every new building block adds a parameter.
     */
    public function __construct(
        public protected(set) StateHandler $state,
        public protected(set) ActorHandler $actor,
        public protected(set) PubSubHandler $pubsub,
        #[\SensitiveParameter]
        public protected(set) SecretsHandler $secret,
        public protected(set) BindingHandler $binding,
        public protected(set) InvokeHandler $invoke,
        public protected(set) SidecarHandler $sidecar,
        public protected(set) WorkflowHandler $workflow,
        public protected(set) ConfigurationHandler $configuration,
        public protected(set) LockHandler $lock,
        public protected(set) MetadataHandler $metadata,
        public protected(set) JobsHandler $jobs,
        public protected(set) CryptoHandler $crypto,
        public protected(set) ConversationHandler $conversation,
        public protected(set) BinaryStoreHandler $binaryStore,
        public protected(set) SearchHandler $search,
        public protected(set) VectorHandler $vector,
    ) {}

    /**
     * @param ?LoggerInterface $logger also logs every HTTP call to the sidecar at debug level when using the default client
     * @param ?float $timeout total call timeout in seconds (`null` for no limit)
     * @param int $retries retry count for idempotent calls (GET, PUT, DELETE, HEAD, OPTIONS) on missing response or
     *                     `503` with exponential backoff. POST and PATCH are never retried. Deletes carrying an
     *                     ETag are retried only on `503`
     * @param ?RpcTransport $rpc for the few operations without an HTTP API; connects to `DAPR_GRPC_ENDPOINT` or
     *                           `DAPR_GRPC_PORT` when omitted
     *
     * @throws \InvalidArgumentException when `timeout`, `connectTimeout`, or `retries` is combined with
     *                                   `transport`
     */
    // @mago-expect lint:excessive-parameter-list — all arguments are optional named settings
    public static function create(
        ?LoggerInterface $logger = null,
        ?ReentrancyTokenContext $reentrancyTokenContext = null,
        ?float $timeout = CurlTransport::DEFAULT_TIMEOUT,
        float $connectTimeout = CurlTransport::DEFAULT_CONNECT_TIMEOUT,
        int $retries = 0,
        ?SidecarTransport $transport = null,
        ?RpcTransport $rpc = null,
    ): self {
        $defaults =
            $timeout === CurlTransport::DEFAULT_TIMEOUT
            && $connectTimeout === CurlTransport::DEFAULT_CONNECT_TIMEOUT
            && $retries === 0;
        if ($transport !== null && !$defaults) {
            throw new \InvalidArgumentException(
                'timeout, connectTimeout and retries configure the default transport; with transport, set them on the '
                . 'one you pass (new CurlTransport(SidecarConfig::fromEnvironment(), timeout: ..., retries: ...)).',
            );
        }
        $sidecar = SidecarConfig::fromEnvironment();
        CurlTransport::milliseconds($timeout ?? 0.0);
        CurlTransport::milliseconds($connectTimeout);
        // Many requests of an app never call the sidecar: PHP runs the constructor on first use.
        /** @var SidecarTransport $transport */
        $transport ??= new \ReflectionClass(CurlTransport::class)->newLazyGhost(
            static fn(CurlTransport $new) => $new->__construct($sidecar, $timeout, $connectTimeout, $logger, $retries),
        );
        $rpc ??= new GrpcTransport($sidecar, $timeout, $connectTimeout);

        return new LazyClient(static fn(string $handler): object => match ($handler) {
            ActorHandler::class => new ActorHandler(
                $transport,
                reentrancyTokenContext: $reentrancyTokenContext ?? new ReentrancyTokenContext(),
                rpc: $rpc,
            ),
            SidecarHandler::class => new SidecarHandler($transport, logger: $logger ?? new NullLogger()),
            JobsHandler::class => new JobsHandler($transport, $rpc),
            WorkflowHandler::class => new WorkflowHandler($transport, $rpc),
            // @mago-expect analysis:unknown-class-instantiation — LazyClient asks only for its own handlers
            default => new $handler($transport),
        });
    }
}
