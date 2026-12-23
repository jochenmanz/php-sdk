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
use Dapr\Client\Transport\GrpcTransport;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Client\Transport\RpcTransport;
use Dapr\Client\Transport\SidecarTransport;
use GuzzleHttp\ClientInterface;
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
        public readonly StateHandler $state,
        public readonly ActorHandler $actor,
        public readonly PubSubHandler $pubsub,
        #[\SensitiveParameter]
        public readonly SecretsHandler $secret,
        public readonly BindingHandler $binding,
        public readonly InvokeHandler $invoke,
        public readonly SidecarHandler $sidecar,
        public readonly WorkflowHandler $workflow,
        public readonly ConfigurationHandler $configuration,
        public readonly LockHandler $lock,
        public readonly MetadataHandler $metadata,
        public readonly JobsHandler $jobs,
        public readonly CryptoHandler $crypto,
        public readonly ConversationHandler $conversation,
        public readonly BinaryStoreHandler $binaryStore,
        public readonly SearchHandler $search,
        public readonly VectorHandler $vector,
    ) {}

    /**
     * @param ?ClientInterface $httpClient custom Guzzle client to use instead of the default; configure its timeouts,
     *                                     retries, and logging yourself (combining with those options throws)
     * @param ?LoggerInterface $logger also logs every HTTP call to the sidecar at debug level when using the default client
     * @param ?float $timeout total call timeout in seconds (`null` for no limit)
     * @param int $retries retry count for idempotent calls (GET, PUT, DELETE, HEAD, OPTIONS) on missing response or
     *                     `503` with exponential backoff. POST and PATCH are never retried. Deletes carrying an
     *                     ETag are retried only on `503`
     * @param ?RpcTransport $rpc for the few operations without an HTTP API; connects to `DAPR_GRPC_ENDPOINT` or
     *                           `DAPR_GRPC_PORT` when omitted
     *
     * @throws \InvalidArgumentException when `timeout`, `connectTimeout`, or `retries` is combined with `httpClient`
     *                                   or `transport`
     */
    // @mago-expect lint:excessive-parameter-list — all arguments are optional named settings
    public static function create(
        ?ClientInterface $httpClient = null,
        ?LoggerInterface $logger = null,
        ?ReentrancyTokenContext $reentrancyTokenContext = null,
        ?float $timeout = DaprHttpClient::DEFAULT_TIMEOUT,
        float $connectTimeout = DaprHttpClient::DEFAULT_CONNECT_TIMEOUT,
        int $retries = 0,
        ?SidecarTransport $transport = null,
        ?RpcTransport $rpc = null,
    ): self {
        $defaults =
            $timeout === DaprHttpClient::DEFAULT_TIMEOUT
            && $connectTimeout === DaprHttpClient::DEFAULT_CONNECT_TIMEOUT
            && $retries === 0;
        if (($httpClient !== null || $transport !== null) && !$defaults) {
            throw new \InvalidArgumentException(
                'timeout, connectTimeout and retries configure the default HTTP client; with httpClient or transport, '
                . 'set them on the client you pass (DaprHttpClient::sidecar(timeout: ..., retries: ...)).',
            );
        }
        if ($httpClient !== null && $transport !== null) {
            throw new \InvalidArgumentException('Pass either httpClient or transport, not both.');
        }

        $transport ??= new GuzzleTransport(
            $httpClient ?? DaprHttpClient::fromEnvironment(
                timeout: $timeout,
                connectTimeout: $connectTimeout,
                logger: $logger,
                retries: $retries,
            ),
        );

        $rpc ??= new GrpcTransport(SidecarConfig::fromEnvironment(), $timeout, $connectTimeout);

        return new self(
            state: new StateHandler($transport),
            actor: new ActorHandler(
                $transport,
                reentrancyTokenContext: $reentrancyTokenContext ?? new ReentrancyTokenContext(),
                rpc: $rpc,
            ),
            pubsub: new PubSubHandler($transport),
            secret: new SecretsHandler($transport),
            binding: new BindingHandler($transport),
            invoke: new InvokeHandler($transport),
            sidecar: new SidecarHandler($transport, logger: $logger ?? new NullLogger()),
            workflow: new WorkflowHandler($transport, $rpc),
            configuration: new ConfigurationHandler($transport),
            lock: new LockHandler($transport),
            metadata: new MetadataHandler($transport),
            jobs: new JobsHandler($transport, $rpc),
            crypto: new CryptoHandler($transport),
            conversation: new ConversationHandler($transport),
            binaryStore: new BinaryStoreHandler($transport),
            search: new SearchHandler($transport),
            vector: new VectorHandler($transport),
        );
    }
}
