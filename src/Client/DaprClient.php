<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// @mago-expect lint:excessive-parameter-list — DaprClient facade composes all building blocks by design
class DaprClient
{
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
        public readonly PromiseHandler $promiseHandler,
        public readonly ?JobsHandler $jobs = null,
        public readonly ?CryptoHandler $crypto = null,
        public readonly ?ConversationHandler $conversation = null,
    ) {}

    /**
     * Builds a client with every building block, without a container. All handlers share one HTTP client: by default
     * {@see DaprHttpClient::sidecar()} on `DAPR_HTTP_PORT`. The actor handler gets a reentrancy context, so the client
     * can be passed to {@see \Dapr\AppCallback\DaprAppBuilder::daprClient()}.
     */
    public static function create(
        ?Client $httpClient = null,
        ?LoggerInterface $logger = null,
        ?ReentrancyTokenContext $reentrancyTokenContext = null,
    ): self {
        $http = $httpClient ?? DaprHttpClient::sidecar(getenv('DAPR_HTTP_PORT') ?: null);
        $promises = new PromiseHandler();

        return new self(
            state: new StateHandler($http, $promises),
            actor: new ActorHandler($http, $promises, $reentrancyTokenContext ?? new ReentrancyTokenContext()),
            pubsub: new PubSubHandler($http, $promises),
            secret: new SecretsHandler($http, $promises),
            binding: new BindingHandler($http, $promises),
            invoke: new InvokeHandler($http, $promises),
            sidecar: new SidecarHandler($http, $logger ?? new NullLogger()),
            workflow: new WorkflowHandler($http, $promises),
            configuration: new ConfigurationHandler($http, $promises),
            lock: new LockHandler($http, $promises),
            metadata: new MetadataHandler($http, $promises),
            promiseHandler: $promises,
            jobs: new JobsHandler($http, $promises),
            crypto: new CryptoHandler($http, $promises),
            conversation: new ConversationHandler($http, $promises),
        );
    }
}
