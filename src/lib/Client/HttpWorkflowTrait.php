<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Deserialization\IDeserializer;
use Dapr\Serialization\ISerializer;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Trait HttpWorkflowTrait
 * @package Dapr\Client
 */
// @mago-expect lint:too-many-methods — one trait per Dapr workflow API surface
trait HttpWorkflowTrait
{
    use PromiseHandlingTrait;

    protected ISerializer $serializer;
    protected IDeserializer $deserializer;
    protected Client $httpClient;

    /**
     * Start a new workflow instance
     */
    public function startWorkflow(string $workflowName, mixed $input = null, null|string $instanceId = null): string
    {
        return $this->startWorkflowAsync($workflowName, $input, $instanceId)->wait(true);
    }

    /**
     * Start a new workflow instance (async)
     */
    public function startWorkflowAsync(
        string $workflowName,
        mixed $input = null,
        null|string $instanceId = null,
    ): PromiseInterface {
        $queryParams = [];
        if ($instanceId !== null) {
            $queryParams['instanceID'] = $instanceId;
        }

        $options = [
            'query' => $queryParams,
            'body' => $input !== null ? $this->serializer->asJson($input) : null,
        ];

        $workflowName = rawurlencode($workflowName);
        return $this->handlePromise(
            $this->httpClient->postAsync("/v1.0/workflows/dapr/{$workflowName}/start", $options),
            $this->parseStartWorkflowResponse(...),
        );
    }

    /**
     * Parse the start workflow response
     */
    private function parseStartWorkflowResponse(ResponseInterface $response): string
    {
        $result = json_decode($response->getBody()->getContents(), true);
        return $result['instanceID'];
    }

    /**
     * Get workflow state
     */
    public function getWorkflowState(string $instanceId): WorkflowState
    {
        return $this->getWorkflowStateAsync($instanceId)->wait(true);
    }

    /**
     * Get workflow state (async)
     */
    public function getWorkflowStateAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->handlePromise(
            $this->httpClient->getAsync("/v1.0/workflows/dapr/{$instanceId}"),
            $this->parseWorkflowStateResponse(...),
        );
    }

    /**
     * Parse the workflow state response
     */
    private function parseWorkflowStateResponse(ResponseInterface $response): WorkflowState
    {
        $data = json_decode($response->getBody()->getContents(), true);

        return new WorkflowState(
            instanceId: $data['instanceID'],
            workflowName: $data['workflowName'],
            runtimeStatus: WorkflowStatus::from($data['runtimeStatus']),
            createdAt: new \DateTimeImmutable($data['createdAt']),
            lastUpdatedAt: new \DateTimeImmutable($data['lastUpdatedAt']),
            properties: $data['properties'] ?? [],
        );
    }

    /**
     * Terminate a workflow
     */
    public function terminateWorkflow(string $instanceId): void
    {
        $this->terminateWorkflowAsync($instanceId)->wait(true);
    }

    /**
     * Terminate a workflow (async)
     */
    public function terminateWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->handlePromise($this->httpClient->postAsync("/v1.0/workflows/dapr/{$instanceId}/terminate"));
    }

    /**
     * Pause a workflow
     */
    public function pauseWorkflow(string $instanceId): void
    {
        $this->pauseWorkflowAsync($instanceId)->wait(true);
    }

    /**
     * Pause a workflow (async)
     */
    public function pauseWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->handlePromise($this->httpClient->postAsync("/v1.0/workflows/dapr/{$instanceId}/pause"));
    }

    /**
     * Resume a workflow
     */
    public function resumeWorkflow(string $instanceId): void
    {
        $this->resumeWorkflowAsync($instanceId)->wait(true);
    }

    /**
     * Resume a workflow (async)
     */
    public function resumeWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->handlePromise($this->httpClient->postAsync("/v1.0/workflows/dapr/{$instanceId}/resume"));
    }

    /**
     * Purge a workflow
     */
    public function purgeWorkflow(string $instanceId): void
    {
        $this->purgeWorkflowAsync($instanceId)->wait(true);
    }

    /**
     * Purge a workflow (async)
     */
    public function purgeWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return $this->handlePromise($this->httpClient->postAsync("/v1.0/workflows/dapr/{$instanceId}/purge"));
    }

    /**
     * Raise an event on a workflow
     */
    public function raiseWorkflowEvent(string $instanceId, string $eventName, mixed $eventData = null): void
    {
        $this->raiseWorkflowEventAsync($instanceId, $eventName, $eventData)->wait(true);
    }

    /**
     * Raise an event on a workflow (async)
     */
    public function raiseWorkflowEventAsync(
        string $instanceId,
        string $eventName,
        mixed $eventData = null,
    ): PromiseInterface {
        $instanceId = rawurlencode($instanceId);
        $eventName = rawurlencode($eventName);

        $options = [
            'body' => $eventData !== null ? $this->serializer->asJson($eventData) : null,
        ];

        return $this->handlePromise($this->httpClient->postAsync(
            "/v1.0/workflows/dapr/{$instanceId}/raiseEvent/{$eventName}",
            $options,
        ));
    }
}
