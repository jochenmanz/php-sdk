<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Client\Grpc\GrpcConnection;
use Dapr\Client\Grpc\RpcInvoker;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Promise\PromiseInterface;

/** Optional gRPC workflow management alongside the HTTP workflow lifecycle handler. */
// @mago-expect lint:cyclomatic-complexity — three RPCs preserve the presence of optional protocol fields
final class WorkflowClient
{
    public function __construct(
        private RpcInvoker $rpc,
    ) {}

    public static function fromEnvironment(float $timeout = 60.0): self
    {
        return new self(GrpcConnection::fromEnvironment($timeout));
    }

    public function getWorkflowHistory(string $instanceId): WorkflowHistory
    {
        return $this->getWorkflowHistoryAsync($instanceId)->wait(true);
    }

    /** @return PromiseInterface<WorkflowHistory> */
    public function getWorkflowHistoryAsync(string $instanceId): PromiseInterface
    {
        $request = new Proto\GetInstanceHistoryRequest();
        $request->setInstanceId($instanceId);

        return $this->rpc
            ->unary('/TaskHubSidecarService/GetInstanceHistory', $request, Proto\GetInstanceHistoryResponse::class)
            ->then(static function (Proto\GetInstanceHistoryResponse $response) use ($instanceId): WorkflowHistory {
                $events = [];
                foreach ($response->getEvents() as $event) {
                    $type = $event->getEventType();
                    /** @var array<string, mixed> $json */
                    $json = JsonHelper::decode($event->serializeToJsonString());
                    /** @var array<string, mixed> $data */
                    $data = $json[$type] ?? [];
                    $timestamp = $event->getTimestamp()?->toDateTime();
                    $events[] = new WorkflowHistoryEvent(
                        $event->getEventId(),
                        $type,
                        $timestamp !== null ? \DateTimeImmutable::createFromMutable($timestamp) : null,
                        $data,
                    );
                }

                return new WorkflowHistory($instanceId, $events);
            });
    }

    /** Returns IDs only; Dapr does not support status or date filters on this RPC. */
    public function listWorkflowInstances(
        ?int $pageSize = null,
        #[\SensitiveParameter]
        ?string $continuationToken = null,
        ?string $instanceIdPrefix = null,
    ): WorkflowInstancePage {
        return $this->listWorkflowInstancesAsync($pageSize, $continuationToken, $instanceIdPrefix)->wait(true);
    }

    /** @return PromiseInterface<WorkflowInstancePage> */
    public function listWorkflowInstancesAsync(
        ?int $pageSize = null,
        #[\SensitiveParameter]
        ?string $continuationToken = null,
        ?string $instanceIdPrefix = null,
    ): PromiseInterface {
        if ($pageSize !== null && ($pageSize < 1 || $pageSize > 4_294_967_295)) {
            throw new \InvalidArgumentException('Page size must be between 1 and 4294967295, or null.');
        }

        $request = new Proto\ListInstanceIDsRequest();
        if ($pageSize !== null) {
            $request->setPageSize($pageSize);
        }
        if ($continuationToken !== null) {
            $request->setContinuationToken($continuationToken);
        }
        if ($instanceIdPrefix !== null) {
            $request->setInstanceIdPrefix($instanceIdPrefix);
        }

        return $this->rpc
            ->unary('/TaskHubSidecarService/ListInstanceIDs', $request, Proto\ListInstanceIDsResponse::class)
            ->then(
                static fn(Proto\ListInstanceIDsResponse $response): WorkflowInstancePage => new WorkflowInstancePage(
                    iterator_to_array($response->getInstanceIds(), false),
                    $response->hasContinuationToken() === true && $response->getContinuationToken() !== ''
                        ? $response->getContinuationToken()
                        : null,
                ),
            );
    }

    /**
     * Forks persisted history at an activity or child-workflow event ID. Input replaces that next operation's input
     * only when overwriteInput is true (including an explicit JSON null). No automatic retry is performed.
     */
    // @mago-expect lint:excessive-parameter-list — preserve named access to the rerun RPC's independent options
    public function rerunWorkflow(
        string $instanceId,
        int $eventId,
        ?string $newInstanceId = null,
        mixed $input = null,
        bool $overwriteInput = false,
        ?string $newChildWorkflowInstanceId = null,
    ): WorkflowRerunResult {
        return $this->rerunWorkflowAsync(
            $instanceId,
            $eventId,
            $newInstanceId,
            $input,
            $overwriteInput,
            $newChildWorkflowInstanceId,
        )->wait(true);
    }

    /** @return PromiseInterface<WorkflowRerunResult> */
    // @mago-expect lint:excessive-parameter-list — same named options as the blocking RPC
    public function rerunWorkflowAsync(
        string $instanceId,
        int $eventId,
        ?string $newInstanceId = null,
        mixed $input = null,
        // @mago-expect lint:no-boolean-flag-parameter — the protocol distinguishes omitted input from an explicit null replacement
        bool $overwriteInput = false,
        ?string $newChildWorkflowInstanceId = null,
    ): PromiseInterface {
        if ($eventId < 0 || $eventId > 4_294_967_295) {
            throw new \InvalidArgumentException('Event ID must be an unsigned 32-bit integer.');
        }

        $request = new Proto\RerunWorkflowFromEventRequest();
        $request->setSourceInstanceID($instanceId);
        $request->setEventID($eventId);
        $request->setOverwriteInput($overwriteInput);
        if ($newInstanceId !== null) {
            $request->setNewInstanceID($newInstanceId);
        }
        if ($newChildWorkflowInstanceId !== null) {
            $request->setNewChildWorkflowInstanceID($newChildWorkflowInstanceId);
        }
        if ($overwriteInput) {
            $request->setInputUnwrapped(JsonHelper::encode($input));
        }

        return $this->rpc
            ->unary(
                '/TaskHubSidecarService/RerunWorkflowFromEvent',
                $request,
                Proto\RerunWorkflowFromEventResponse::class,
            )
            ->then(
                static fn(Proto\RerunWorkflowFromEventResponse $response): WorkflowRerunResult => new WorkflowRerunResult(
                    $response->getNewInstanceID(),
                    $response->getStaged(),
                ),
            );
    }
}
