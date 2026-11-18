<?php

declare(strict_types=1);

namespace Dapr\Client\Grpc;

use Dapr\Proto\Common\V1\StateItem;
use Dapr\Proto\Runtime\V1\GetStateRequest;
use Dapr\Proto\Runtime\V1\GetStateResponse;
use Dapr\Proto\Runtime\V1\PublishEventRequest;
use Dapr\Proto\Runtime\V1\SaveStateRequest;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * Byte-preserving shortcuts for the most common operations on DaprGrpcClient.
 * @require-extends \Dapr\Client\DaprGrpcClient
 */
trait RuntimeOperations
{
    /** @param array<string, string> $metadata */
    public function loadState(string $store, string $key, array $metadata = []): GetStateResponse
    {
        return $this->loadStateAsync($store, $key, $metadata)->wait();
    }

    /**
     * @param array<string, string> $metadata
     * @return PromiseInterface<GetStateResponse>
     */
    public function loadStateAsync(string $store, string $key, array $metadata = []): PromiseInterface
    {
        return $this->getStateAsync(new GetStateRequest([
            'store_name' => $store,
            'key' => $key,
            'metadata' => $metadata,
        ]));
    }

    /** @param array<string, string> $metadata */
    public function storeState(string $store, string $key, string $bytes, array $metadata = []): void
    {
        $this->storeStateAsync($store, $key, $bytes, $metadata)->wait();
    }

    /**
     * @param array<string, string> $metadata
     * @return PromiseInterface<null>
     */
    public function storeStateAsync(string $store, string $key, string $bytes, array $metadata = []): PromiseInterface
    {
        return $this->saveStateAsync(new SaveStateRequest([
            'store_name' => $store,
            'states' => [new StateItem(['key' => $key, 'value' => $bytes, 'metadata' => $metadata])],
        ]))->then(static fn(\Google\Protobuf\GPBEmpty $response): null => null);
    }

    /** @param array<string, string> $metadata */
    public function publish(
        string $pubsub,
        string $topic,
        string $bytes,
        string $contentType = 'application/json',
        array $metadata = [],
    ): void {
        $this->publishAsync($pubsub, $topic, $bytes, $contentType, $metadata)->wait();
    }

    /**
     * @param array<string, string> $metadata
     * @return PromiseInterface<null>
     */
    public function publishAsync(
        string $pubsub,
        string $topic,
        string $bytes,
        string $contentType = 'application/json',
        array $metadata = [],
    ): PromiseInterface {
        return $this->publishEventAsync(new PublishEventRequest([
            'pubsub_name' => $pubsub,
            'topic' => $topic,
            'data' => $bytes,
            'data_content_type' => $contentType,
            'metadata' => $metadata,
        ]))->then(static fn(\Google\Protobuf\GPBEmpty $response): null => null);
    }
}
