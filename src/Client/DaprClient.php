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
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Client\Transport\SidecarTransport;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * One entry point to every Dapr building block, each a public property: `$client->state`, `->pubsub`, `->actor`,
 * `->invoke`, `->binding`, `->secret`, `->workflow`, `->configuration`, `->lock`, `->metadata`, `->sidecar`,
 * `->jobs`, `->crypto` and `->conversation`. Every operation has a blocking method. In the building blocks that are
 * not yet converted to the Fiber model it also has an `...Async` twin that returns a promise; a converted one
 * (state, binding, metadata, secrets, conversation, invoke, jobs, vector, search, binary store, crypto, actors) suspends the calling task inside
 * {@see \Dapr\Concurrency\Concurrent::all()} instead.
 *
 * Build it with {@see create()}; the constructor is for the framework bridges and may gain building blocks in any
 * release. Failures raise {@see \Dapr\Exceptions\DaprException}: the sidecar's HTTP status and
 * `errorCode` are on the exception, and {@see \Dapr\Exceptions\SidecarUnavailable} means no response arrived.
 */
// @mago-expect lint:excessive-parameter-list — DaprClient facade composes all building blocks by design
class DaprClient
{
    /**
     * @internal use {@see create()}; the framework bridges call this, and it gains a parameter per new building block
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
     * Builds a client with every building block, without a container. All handlers share one transport: by default a
     * {@see GuzzleTransport} over {@see DaprHttpClient::fromEnvironment()}, which finds the sidecar through
     * `DAPR_HTTP_ENDPOINT` or `DAPR_HTTP_PORT`. The actor handler gets a reentrancy context, so the client can be
     * passed to {@see \Dapr\AppCallback\DaprAppBuilder::daprClient()}.
     *
     * @param ?ClientInterface $httpClient a Guzzle client to send through instead of the default one; configure its
     *                                     timeouts, retries and logging yourself (combining it with those arguments
     *                                     throws)
     * @param ?LoggerInterface $logger also logs every sidecar call at debug level when the default client is used
     * @param ?float $timeout seconds a whole call may take; null for no limit. Configuration subscriptions are never cut
     * @param float $connectTimeout seconds to wait for the connection to the sidecar
     * @param int $retries how often to retry an idempotent call (GET, PUT, DELETE, HEAD) that got no response or a
     *                     `503`, with exponential backoff; calls that may have changed something are never retried
     * @param ?SidecarTransport $transport replaces the whole transport, for example with a fake sidecar in tests
     *
     * @throws \InvalidArgumentException when `timeout`, `connectTimeout` or `retries` are combined with `httpClient`
     *                                   or `transport`, which they cannot configure
     */
    // @mago-expect lint:excessive-parameter-list — every argument is an optional, named setting
    public static function create(
        ?ClientInterface $httpClient = null,
        ?LoggerInterface $logger = null,
        ?ReentrancyTokenContext $reentrancyTokenContext = null,
        ?float $timeout = DaprHttpClient::DEFAULT_TIMEOUT,
        float $connectTimeout = DaprHttpClient::DEFAULT_CONNECT_TIMEOUT,
        int $retries = 0,
        ?SidecarTransport $transport = null,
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

        return new self(
            state: new StateHandler($transport),
            actor: new ActorHandler(
                $transport,
                reentrancyTokenContext: $reentrancyTokenContext ?? new ReentrancyTokenContext(),
            ),
            pubsub: new PubSubHandler($transport),
            secret: new SecretsHandler($transport),
            binding: new BindingHandler($transport),
            invoke: new InvokeHandler($transport),
            sidecar: new SidecarHandler($transport, logger: $logger ?? new NullLogger()),
            workflow: new WorkflowHandler($transport),
            configuration: new ConfigurationHandler($transport),
            lock: new LockHandler($transport),
            metadata: new MetadataHandler($transport),
            jobs: new JobsHandler($transport),
            crypto: new CryptoHandler($transport),
            conversation: new ConversationHandler($transport),
            binaryStore: new BinaryStoreHandler($transport),
            search: new SearchHandler($transport),
            vector: new VectorHandler($transport),
        );
    }

    /** Create the typed gRPC runtime client, sharing the canonical sidecar environment settings. */
    public static function grpc(float $timeout = 60.0): DaprGrpcClient
    {
        return DaprGrpcClient::fromEnvironment($timeout);
    }
}
