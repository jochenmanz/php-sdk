<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class BindingHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * @throws DaprException
     */
    public function send(
        \Dapr\Client\BindingRequest $bindingRequest,
        string $dataType = 'array',
    ): \Dapr\Client\BindingResponse {
        $response = Await::on($this->sendRequest($bindingRequest), $this->transport);

        // After the wait, in the calling task: the hydration is the caller's code and may read the task's context
        return new \Dapr\Client\BindingResponse(
            $bindingRequest,
            Hydrator::hydrate($dataType, JsonHelper::decode($response->getBody()->getContents())),
            $response->getHeaders(),
        );
    }

    /**
     * @return PromiseInterface<ResponseInterface>
     */
    private function sendRequest(\Dapr\Client\BindingRequest $bindingRequest): PromiseInterface
    {
        return $this->transport->request(
            'PUT',
            '/v1.0/bindings/' . PathSegment::encode($bindingRequest->bindingName, 'bindingName'),
            [
                'body' => JsonHelper::encode([
                    'data' => $bindingRequest->data,
                    'metadata' => $bindingRequest->metadata,
                    'operation' => $bindingRequest->operation,
                ]),
            ],
        );
    }
}
