<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Exceptions\WaitTimedOut;
use Dapr\Helpers\JsonHelper;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:too-many-methods — each workflow operation is a public method and a private request builder
// @mago-expect lint:cyclomatic-complexity — the operations plus the shape checks of the answers they read
class WorkflowHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    public function scheduleNewWorkflow(string $workflowName, mixed $input = null, ?string $instanceId = null): string
    {
        return Await::on($this->scheduleNewWorkflowRequest($workflowName, $input, $instanceId), $this->transport);
    }

    /**
     * @return PromiseInterface<string>
     */
    private function scheduleNewWorkflowRequest(
        string $workflowName,
        mixed $input = null,
        ?string $instanceId = null,
    ): PromiseInterface {
        $queryParams = [];
        if ($instanceId !== null) {
            // Later workflow calls use this ID as a path segment; validate it before starting.
            PathSegment::encode($instanceId, 'instanceId');
            $queryParams['instanceID'] = $instanceId;
        }

        $options = [
            'query' => $queryParams,
            'body' => $input !== null ? JsonHelper::encode($input) : null,
        ];

        $workflowName = PathSegment::encode($workflowName, 'workflowName');
        return PromiseHandler::handle(
            $this->transport->request('POST', "/v1.0/workflows/dapr/{$workflowName}/start", $options),
            $this->parseStartWorkflowResponse(...),
        );
    }

    private function parseStartWorkflowResponse(ResponseInterface $response): string
    {
        $result = ResponseJson::decode(
            $response,
            'a JSON object with an instanceID',
            static fn(array $result): bool => ResponseJson::records([$result], ['instanceID']),
        );
        /** @var array{instanceID: string} $result */
        return $result['instanceID'];
    }

    public function getWorkflowState(string $instanceId): WorkflowState
    {
        return Await::on($this->getWorkflowStateRequest($instanceId), $this->transport);
    }

    /**
     * @return PromiseInterface<\Dapr\Workflow\WorkflowState>
     */
    private function getWorkflowStateRequest(string $instanceId): PromiseInterface
    {
        $instanceId = PathSegment::encode($instanceId, 'instanceId');
        return PromiseHandler::handle(
            $this->transport->request('GET', "/v1.0/workflows/dapr/{$instanceId}"),
            $this->parseWorkflowStateResponse(...),
        );
    }

    private function parseWorkflowStateResponse(ResponseInterface $response): WorkflowState
    {
        $expected = 'a JSON object with an instanceID and a runtimeStatus';
        $body = $response->getBody()->getContents();
        // @mago-expect analysis:mixed-assignment — decoded JSON; its shape is checked right below
        $data = ResponseJson::parse($response, $body, $expected);
        if (!ResponseJson::records(
            [$data],
            ['instanceID', 'runtimeStatus'],
            [
                'workflowName' => ['string'],
                'properties' => ['array'],
            ],
        )) {
            throw MalformedResponse::expected($expected, $response, $body);
        }
        /** @var array{
         *     instanceID: string,
         *     workflowName?: string|null,
         *     runtimeStatus: string,
         *     createdAt?: mixed,
         *     lastUpdatedAt?: mixed,
         *     properties?: array<array-key, mixed>|null,
         * } $data
         */

        // Dapr omits empty fields (e.g. workflowName while an instance is still PENDING)
        return new WorkflowState(
            instanceId: $data['instanceID'],
            workflowName: $data['workflowName'] ?? '',
            runtimeStatus: WorkflowStatus::tryFrom($data['runtimeStatus']) ?? throw new DaprException(
                "Unknown workflow runtime status '{$data['runtimeStatus']}'",
            ),
            createdAt: self::timestamp($response, $body, $data, 'createdAt'),
            lastUpdatedAt: self::timestamp($response, $body, $data, 'lastUpdatedAt'),
            properties: $data['properties'] ?? [],
        );
    }

    /**
     * @param array{instanceID: string, ...} $data
     *
     * @throws MalformedResponse when the state has no such time, or one that cannot be read
     */
    private static function timestamp(
        ResponseInterface $response,
        string $body,
        array $data,
        string $field,
    ): \DateTimeImmutable {
        // @mago-expect analysis:mixed-assignment — decoded JSON; checked below
        $value = $data[$field] ?? null;
        try {
            if (is_string($value) && $value !== '') {
                return new \DateTimeImmutable($value);
            }
            $previous = null;
        } catch (\DateMalformedStringException $malformed) {
            $previous = $malformed;
        }

        $status = $response->getStatusCode();
        throw new MalformedResponse(
            "The sidecar's workflow state for '{$data['instanceID']}' has no readable {$field}, so it cannot be trusted.",
            $status,
            $previous,
            statusCode: $status,
            responseBody: $body,
        );
    }

    /**
     * @param float $timeoutSeconds how long to poll in total. No pause runs past it, but a status request already in
     *                              flight when it passes is awaited (the client's own timeout bounds it), and its answer
     *                              is returned when it shows the goal reached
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
     * @param float $timeoutSeconds how long to poll in total. No pause runs past it, but a status request already in
     *                              flight when it passes is awaited (the client's own timeout bounds it), and its answer
     *                              is returned when it shows the goal reached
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
        if ($pollIntervalMs < 0 || is_nan($timeoutSeconds) || $timeoutSeconds < 0) {
            throw new \InvalidArgumentException('The timeout and the poll interval must not be negative');
        }

        // A float, so INF (wait as long as it takes) and huge timeouts do not overflow the integer clock
        $deadline = hrtime(true) + ($timeoutSeconds * 1e9);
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
            // Never past the deadline: the next poll is the last one when the budget runs out first
            Concurrent::delay(min($pollIntervalMs / 1000, max(0, $deadline - hrtime(true)) / 1e9));
        }
    }

    public function terminateWorkflow(string $instanceId): void
    {
        Await::on($this->terminateWorkflowRequest($instanceId), $this->transport);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function terminateWorkflowRequest(string $instanceId): PromiseInterface
    {
        $instanceId = PathSegment::encode($instanceId, 'instanceId');
        return PromiseHandler::handle($this->transport->request(
            'POST',
            "/v1.0/workflows/dapr/{$instanceId}/terminate",
        ));
    }

    public function suspendWorkflow(string $instanceId): void
    {
        Await::on($this->suspendWorkflowRequest($instanceId), $this->transport);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function suspendWorkflowRequest(string $instanceId): PromiseInterface
    {
        $instanceId = PathSegment::encode($instanceId, 'instanceId');
        return PromiseHandler::handle($this->transport->request('POST', "/v1.0/workflows/dapr/{$instanceId}/pause"));
    }

    public function resumeWorkflow(string $instanceId): void
    {
        Await::on($this->resumeWorkflowRequest($instanceId), $this->transport);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function resumeWorkflowRequest(string $instanceId): PromiseInterface
    {
        $instanceId = PathSegment::encode($instanceId, 'instanceId');
        return PromiseHandler::handle($this->transport->request('POST', "/v1.0/workflows/dapr/{$instanceId}/resume"));
    }

    public function purgeWorkflow(string $instanceId): void
    {
        Await::on($this->purgeWorkflowRequest($instanceId), $this->transport);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function purgeWorkflowRequest(string $instanceId): PromiseInterface
    {
        $instanceId = PathSegment::encode($instanceId, 'instanceId');
        return PromiseHandler::handle($this->transport->request('POST', "/v1.0/workflows/dapr/{$instanceId}/purge"));
    }

    public function raiseEvent(string $instanceId, string $eventName, mixed $eventData = null): void
    {
        Await::on($this->raiseEventRequest($instanceId, $eventName, $eventData), $this->transport);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function raiseEventRequest(string $instanceId, string $eventName, mixed $eventData = null): PromiseInterface
    {
        $instanceId = PathSegment::encode($instanceId, 'instanceId');
        $eventName = PathSegment::encode($eventName, 'eventName');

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
