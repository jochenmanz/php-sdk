<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Client\DaprClient;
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

/**
 * Creates each building block handler when it is used for the first time. Most requests need one or two of them, and with
 * PHP-FPM every request would load and create all.
 *
 * @internal
 */
// @mago-expect lint:too-many-properties — one per building block
final class LazyClient extends DaprClient
{
    /**
     * @param \Closure(class-string): object $create creates the handler of the given class
     */
    public function __construct(
        private readonly \Closure $create,
    ) {}

    public protected(set) StateHandler $state {
        get => $this->state ??= $this->handler(StateHandler::class);
    }

    public protected(set) ActorHandler $actor {
        get => $this->actor ??= $this->handler(ActorHandler::class);
    }

    public protected(set) PubSubHandler $pubsub {
        get => $this->pubsub ??= $this->handler(PubSubHandler::class);
    }

    public protected(set) SecretsHandler $secret {
        get => $this->secret ??= $this->handler(SecretsHandler::class);
    }

    public protected(set) BindingHandler $binding {
        get => $this->binding ??= $this->handler(BindingHandler::class);
    }

    public protected(set) InvokeHandler $invoke {
        get => $this->invoke ??= $this->handler(InvokeHandler::class);
    }

    public protected(set) SidecarHandler $sidecar {
        get => $this->sidecar ??= $this->handler(SidecarHandler::class);
    }

    public protected(set) WorkflowHandler $workflow {
        get => $this->workflow ??= $this->handler(WorkflowHandler::class);
    }

    public protected(set) ConfigurationHandler $configuration {
        get => $this->configuration ??= $this->handler(ConfigurationHandler::class);
    }

    public protected(set) LockHandler $lock {
        get => $this->lock ??= $this->handler(LockHandler::class);
    }

    public protected(set) MetadataHandler $metadata {
        get => $this->metadata ??= $this->handler(MetadataHandler::class);
    }

    public protected(set) JobsHandler $jobs {
        get => $this->jobs ??= $this->handler(JobsHandler::class);
    }

    public protected(set) CryptoHandler $crypto {
        get => $this->crypto ??= $this->handler(CryptoHandler::class);
    }

    public protected(set) ConversationHandler $conversation {
        get => $this->conversation ??= $this->handler(ConversationHandler::class);
    }

    public protected(set) BinaryStoreHandler $binaryStore {
        get => $this->binaryStore ??= $this->handler(BinaryStoreHandler::class);
    }

    public protected(set) SearchHandler $search {
        get => $this->search ??= $this->handler(SearchHandler::class);
    }

    public protected(set) VectorHandler $vector {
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
