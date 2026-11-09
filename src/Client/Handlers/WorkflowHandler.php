<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Helpers\JsonHelper;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class WorkflowHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    public function startWorkflow(string $workflowName, mixed $input = null, ?string $instanceId = null): string
    {
        return $this->startWorkflowAsync($workflowName, $input, $instanceId)->wait(true);
    }

    public function startWorkflowAsync(
        string $workflowName,
        mixed $input = null,
        ?string $instanceId = null,
    ): PromiseInterface {
        $queryParams = [];
        if ($instanceId !== null) {
            $queryParams['instanceID'] = $instanceId;
        }

        $options = [
            'query' => $queryParams,
            'body' => $input !== null ? JsonHelper::encode($input) : null,
        ];

        $workflowName = rawurlencode($workflowName);
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync("/v1.0/workflows/dapr/{$workflowName}/start", $options),
            $this->parseStartWorkflowResponse(...),
        );
    }

    private function parseStartWorkflowResponse(ResponseInterface $response): string
    {
        $result = JsonHelper::decode($response->getBody()->getContents());
        return $result['instanceID'];
    }

    public function getWorkflowState(string $instanceId): WorkflowState
    {
        return $this->getWorkflowStateAsync($instanceId)->wait(true);
    }

    public function getWorkflowStateAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/workflows/dapr/{$instanceId}"),
            $this->parseWorkflowStateResponse(...),
        );
    }

    private function parseWorkflowStateResponse(ResponseInterface $response): WorkflowState
    {
        $data = JsonHelper::decode($response->getBody()->getContents());

        // Dapr omits empty fields (e.g. workflowName while an instance is still PENDING)
        return new WorkflowState(
            instanceId: $data['instanceID'],
            workflowName: $data['workflowName'] ?? '',
            runtimeStatus: WorkflowStatus::from($data['runtimeStatus']),
            createdAt: new \DateTimeImmutable($data['createdAt'] ?? '@0'),
            lastUpdatedAt: new \DateTimeImmutable($data['lastUpdatedAt'] ?? '@0'),
            properties: $data['properties'] ?? [],
        );
    }

    public function terminateWorkflow(string $instanceId): void
    {
        $this->terminateWorkflowAsync($instanceId)->wait(true);
    }

    public function terminateWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->promiseHandler->handle($this->httpClient->postAsync(
            "/v1.0/workflows/dapr/{$instanceId}/terminate",
        ));
    }

    public function pauseWorkflow(string $instanceId): void
    {
        $this->pauseWorkflowAsync($instanceId)->wait(true);
    }

    public function pauseWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/workflows/dapr/{$instanceId}/pause"));
    }

    public function resumeWorkflow(string $instanceId): void
    {
        $this->resumeWorkflowAsync($instanceId)->wait(true);
    }

    public function resumeWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/workflows/dapr/{$instanceId}/resume"));
    }

    public function purgeWorkflow(string $instanceId): void
    {
        $this->purgeWorkflowAsync($instanceId)->wait(true);
    }

    public function purgeWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/workflows/dapr/{$instanceId}/purge"));
    }

    public function raiseWorkflowEvent(string $instanceId, string $eventName, mixed $eventData = null): void
    {
        $this->raiseWorkflowEventAsync($instanceId, $eventName, $eventData)->wait(true);
    }

    public function raiseWorkflowEventAsync(
        string $instanceId,
        string $eventName,
        mixed $eventData = null,
    ): PromiseInterface {
        $instanceId = rawurlencode($instanceId);
        $eventName = rawurlencode($eventName);

        $options = [
            'body' => $eventData !== null ? JsonHelper::encode($eventData) : null,
        ];

        return $this->promiseHandler->handle($this->httpClient->postAsync(
            "/v1.0/workflows/dapr/{$instanceId}/raiseEvent/{$eventName}",
            $options,
        ));
    }
}
