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
}
