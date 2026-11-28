<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\WaitTimedOut;
use Dapr\Helpers\JsonHelper;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:too-many-methods — expose the complete Dapr workflow API through this handler
class WorkflowHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    public function scheduleNewWorkflow(string $workflowName, mixed $input = null, ?string $instanceId = null): string
    {
        // @mago-expect lint:inline-variable-return — preserve Guzzle's untyped wait() result as the handler's string contract
        $result = $this->scheduleNewWorkflowAsync($workflowName, $input, $instanceId)->wait(true);
        return $result;
    }

    /**
     * @return PromiseInterface<string>
     */
    public function scheduleNewWorkflowAsync(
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
        return PromiseHandler::handle(
            $this->transport->request('POST', "/v1.0/workflows/dapr/{$workflowName}/start", $options),
            $this->parseStartWorkflowResponse(...),
        );
    }

    private function parseStartWorkflowResponse(ResponseInterface $response): string
    {
        /** @var array{instanceID: string} $result */
        $result = JsonHelper::decode($response->getBody()->getContents());
        return $result['instanceID'];
    }

    public function getWorkflowState(string $instanceId): WorkflowState
    {
        // @mago-expect lint:inline-variable-return — preserve Guzzle's untyped wait() result as the handler's state contract
        $result = $this->getWorkflowStateAsync($instanceId)->wait(true);
        return $result;
    }

    /**
     * @return PromiseInterface<\Dapr\Workflow\WorkflowState>
     */
    public function getWorkflowStateAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return PromiseHandler::handle(
            $this->transport->request('GET', "/v1.0/workflows/dapr/{$instanceId}"),
            $this->parseWorkflowStateResponse(...),
        );
    }

    private function parseWorkflowStateResponse(ResponseInterface $response): WorkflowState
    {
        /** @var array{
         *     instanceID: string,
         *     workflowName?: string|null,
         *     runtimeStatus: string,
         *     createdAt?: string|null,
         *     lastUpdatedAt?: string|null,
         *     properties?: array<array-key, mixed>|null,
         * } $data
         */
        $data = JsonHelper::decode($response->getBody()->getContents());

        // Dapr omits empty fields (e.g. workflowName while an instance is still PENDING)
        return new WorkflowState(
            instanceId: $data['instanceID'],
            workflowName: $data['workflowName'] ?? '',
            runtimeStatus: WorkflowStatus::tryFrom($data['runtimeStatus']) ?? throw new DaprException(
                "Unknown workflow runtime status '{$data['runtimeStatus']}'",
            ),
            createdAt: new \DateTimeImmutable($data['createdAt'] ?? '@0'),
            lastUpdatedAt: new \DateTimeImmutable($data['lastUpdatedAt'] ?? '@0'),
            properties: $data['properties'] ?? [],
        );
    }

    /**
     * Polls until the instance has started running (or already finished), and returns its state then.
     *
     * @param float $timeoutSeconds how long to wait in total
     * @param int $pollIntervalMs pause between two status checks
     *
     * @throws WaitTimedOut when the instance is still pending after `$timeoutSeconds`
     */
    public function waitForWorkflowStart(
        string $instanceId,
        float $timeoutSeconds = 60.0,
        int $pollIntervalMs = 500,
    ): WorkflowState {
        return $this->waitFor(
            $instanceId,
            static fn(WorkflowState $state): bool => $state->runtimeStatus !== WorkflowStatus::PENDING,
            'start',
            $timeoutSeconds,
            $pollIntervalMs,
        );
    }

    /**
     * Polls until the instance has completed, failed, been terminated or canceled, and returns its final state: read
     * the result with {@see WorkflowState::getOutput()} or the cause with {@see WorkflowState::getFailureMessage()}.
     *
     * @param float $timeoutSeconds how long to wait in total
     * @param int $pollIntervalMs pause between two status checks
     *
     * @throws WaitTimedOut when the instance is still running after `$timeoutSeconds`
     */
    public function waitForWorkflowCompletion(
        string $instanceId,
        float $timeoutSeconds = 300.0,
        int $pollIntervalMs = 500,
    ): WorkflowState {
        return $this->waitFor(
            $instanceId,
            static fn(WorkflowState $state): bool => $state->runtimeStatus->isTerminal(),
            'complete',
            $timeoutSeconds,
            $pollIntervalMs,
        );
    }

    /**
     * @param callable(WorkflowState): bool $reached
     */
    private function waitFor(
        string $instanceId,
        callable $reached,
        string $goal,
        float $timeoutSeconds,
        int $pollIntervalMs,
    ): WorkflowState {
        if ($pollIntervalMs < 0 || $timeoutSeconds < 0) {
            throw new \InvalidArgumentException('The timeout and the poll interval must not be negative');
        }

        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1e9);
        while (true) {
            $state = $this->getWorkflowState($instanceId);
            if ($reached($state)) {
                return $state;
            }
            if (hrtime(true) >= $deadline) {
                throw new WaitTimedOut(
                    "Workflow '{$instanceId}' did not {$goal} within {$timeoutSeconds}s; it is {$state->runtimeStatus->value}",
                );
            }
            usleep($pollIntervalMs * 1000);
        }
    }

    public function terminateWorkflow(string $instanceId): void
    {
        $this->terminateWorkflowAsync($instanceId)->wait(true);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function terminateWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return PromiseHandler::handle($this->transport->request(
            'POST',
            "/v1.0/workflows/dapr/{$instanceId}/terminate",
        ));
    }

    public function suspendWorkflow(string $instanceId): void
    {
        $this->suspendWorkflowAsync($instanceId)->wait(true);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function suspendWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return PromiseHandler::handle($this->transport->request('POST', "/v1.0/workflows/dapr/{$instanceId}/pause"));
    }

    public function resumeWorkflow(string $instanceId): void
    {
        $this->resumeWorkflowAsync($instanceId)->wait(true);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function resumeWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return PromiseHandler::handle($this->transport->request('POST', "/v1.0/workflows/dapr/{$instanceId}/resume"));
    }

    public function purgeWorkflow(string $instanceId): void
    {
        $this->purgeWorkflowAsync($instanceId)->wait(true);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function purgeWorkflowAsync(string $instanceId): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        return PromiseHandler::handle($this->transport->request('POST', "/v1.0/workflows/dapr/{$instanceId}/purge"));
    }

    public function raiseEvent(string $instanceId, string $eventName, mixed $eventData = null): void
    {
        $this->raiseEventAsync($instanceId, $eventName, $eventData)->wait(true);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function raiseEventAsync(string $instanceId, string $eventName, mixed $eventData = null): PromiseInterface
    {
        $instanceId = rawurlencode($instanceId);
        $eventName = rawurlencode($eventName);

        $options = [
            'body' => $eventData !== null ? JsonHelper::encode($eventData) : null,
        ];

        return PromiseHandler::handle($this->transport->request(
            'POST',
            "/v1.0/workflows/dapr/{$instanceId}/raiseEvent/{$eventName}",
            $options,
        ));
    }
}
