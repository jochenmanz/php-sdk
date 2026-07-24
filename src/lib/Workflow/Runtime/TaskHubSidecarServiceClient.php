<?php

// GENERATED CODE -- DO NOT EDIT!

// Original file comments:
// Copyright (c) Microsoft Corporation.
// Licensed under the MIT License.
//
namespace Dapr\Workflow\Runtime;

/**
 */
class TaskHubSidecarServiceClient extends \Grpc\BaseStub
{
    /**
     * @param string $hostname hostname
     * @param array $opts channel options
     * @param \Grpc\Channel $channel (optional) re-use channel object
     */
    public function __construct($hostname, $opts, $channel = null)
    {
        parent::__construct($hostname, $opts, $channel);
    }

    /**
     * Sends a hello request to the sidecar service.
     * @param \Google\Protobuf\GPBEmpty $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Google\Protobuf\GPBEmpty>
     */
    public function Hello(\Google\Protobuf\GPBEmpty $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/Hello',
            $argument,
            ['\Google\Protobuf\GPBEmpty', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Starts a new orchestration instance.
     * @param \Dapr\Workflow\Runtime\CreateInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\CreateInstanceResponse>
     */
    public function StartInstance(\Dapr\Workflow\Runtime\CreateInstanceRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/StartInstance',
            $argument,
            ['\Dapr\Workflow\Runtime\CreateInstanceResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Gets the status of an existing orchestration instance.
     * @param \Dapr\Workflow\Runtime\GetInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\GetInstanceResponse>
     */
    public function GetInstance(\Dapr\Workflow\Runtime\GetInstanceRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/GetInstance',
            $argument,
            ['\Dapr\Workflow\Runtime\GetInstanceResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Rewinds an orchestration instance to last known good state and replays from there.
     * @param \Dapr\Workflow\Runtime\RewindInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\RewindInstanceResponse>
     */
    public function RewindInstance(
        \Dapr\Workflow\Runtime\RewindInstanceRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/RewindInstance',
            $argument,
            ['\Dapr\Workflow\Runtime\RewindInstanceResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Restarts an orchestration instance.
     * @param \Dapr\Workflow\Runtime\RestartInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\RestartInstanceResponse>
     */
    public function RestartInstance(
        \Dapr\Workflow\Runtime\RestartInstanceRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/RestartInstance',
            $argument,
            ['\Dapr\Workflow\Runtime\RestartInstanceResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Waits for an orchestration instance to reach a running or completion state.
     * @param \Dapr\Workflow\Runtime\GetInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\GetInstanceResponse>
     */
    public function WaitForInstanceStart(
        \Dapr\Workflow\Runtime\GetInstanceRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/WaitForInstanceStart',
            $argument,
            ['\Dapr\Workflow\Runtime\GetInstanceResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Waits for an orchestration instance to reach a completion state (completed, failed, terminated, etc.).
     * @param \Dapr\Workflow\Runtime\GetInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\GetInstanceResponse>
     */
    public function WaitForInstanceCompletion(
        \Dapr\Workflow\Runtime\GetInstanceRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/WaitForInstanceCompletion',
            $argument,
            ['\Dapr\Workflow\Runtime\GetInstanceResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Raises an event to a running orchestration instance.
     * @param \Dapr\Workflow\Runtime\RaiseEventRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\RaiseEventResponse>
     */
    public function RaiseEvent(\Dapr\Workflow\Runtime\RaiseEventRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/RaiseEvent',
            $argument,
            ['\Dapr\Workflow\Runtime\RaiseEventResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Terminates a running orchestration instance.
     * @param \Dapr\Workflow\Runtime\TerminateRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\TerminateResponse>
     */
    public function TerminateInstance(\Dapr\Workflow\Runtime\TerminateRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/TerminateInstance',
            $argument,
            ['\Dapr\Workflow\Runtime\TerminateResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Suspends a running orchestration instance.
     * @param \Dapr\Workflow\Runtime\SuspendRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\SuspendResponse>
     */
    public function SuspendInstance(\Dapr\Workflow\Runtime\SuspendRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/SuspendInstance',
            $argument,
            ['\Dapr\Workflow\Runtime\SuspendResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Resumes a suspended orchestration instance.
     * @param \Dapr\Workflow\Runtime\ResumeRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\ResumeResponse>
     */
    public function ResumeInstance(\Dapr\Workflow\Runtime\ResumeRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/ResumeInstance',
            $argument,
            ['\Dapr\Workflow\Runtime\ResumeResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * @param \Dapr\Workflow\Runtime\QueryInstancesRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\QueryInstancesResponse>
     */
    public function QueryInstances(
        \Dapr\Workflow\Runtime\QueryInstancesRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/QueryInstances',
            $argument,
            ['\Dapr\Workflow\Runtime\QueryInstancesResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * @param \Dapr\Workflow\Runtime\ListInstanceIdsRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\ListInstanceIdsResponse>
     */
    public function ListInstanceIds(
        \Dapr\Workflow\Runtime\ListInstanceIdsRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/ListInstanceIds',
            $argument,
            ['\Dapr\Workflow\Runtime\ListInstanceIdsResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * @param \Dapr\Workflow\Runtime\PurgeInstancesRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\PurgeInstancesResponse>
     */
    public function PurgeInstances(
        \Dapr\Workflow\Runtime\PurgeInstancesRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/PurgeInstances',
            $argument,
            ['\Dapr\Workflow\Runtime\PurgeInstancesResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * @param \Dapr\Workflow\Runtime\GetWorkItemsRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\ServerStreamingCall
     */
    public function GetWorkItems(\Dapr\Workflow\Runtime\GetWorkItemsRequest $argument, $metadata = [], $options = [])
    {
        return $this->_serverStreamRequest(
            '/TaskHubSidecarService/GetWorkItems',
            $argument,
            ['\Dapr\Workflow\Runtime\WorkItem', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * @param \Dapr\Workflow\Runtime\ActivityResponse $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\CompleteTaskResponse>
     */
    public function CompleteActivityTask(
        \Dapr\Workflow\Runtime\ActivityResponse $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/CompleteActivityTask',
            $argument,
            ['\Dapr\Workflow\Runtime\CompleteTaskResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * @param \Dapr\Workflow\Runtime\OrchestratorResponse $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\CompleteTaskResponse>
     */
    public function CompleteOrchestratorTask(
        \Dapr\Workflow\Runtime\OrchestratorResponse $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/CompleteOrchestratorTask',
            $argument,
            ['\Dapr\Workflow\Runtime\CompleteTaskResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * @param \Dapr\Workflow\Runtime\EntityBatchResult $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\CompleteTaskResponse>
     */
    public function CompleteEntityTask(
        \Dapr\Workflow\Runtime\EntityBatchResult $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/CompleteEntityTask',
            $argument,
            ['\Dapr\Workflow\Runtime\CompleteTaskResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Gets the history of an orchestration instance as a stream of events.
     * @param \Dapr\Workflow\Runtime\StreamInstanceHistoryRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\ServerStreamingCall
     */
    public function StreamInstanceHistory(
        \Dapr\Workflow\Runtime\StreamInstanceHistoryRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_serverStreamRequest(
            '/TaskHubSidecarService/StreamInstanceHistory',
            $argument,
            ['\Dapr\Workflow\Runtime\HistoryChunk', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Deletes and Creates the necessary resources for the orchestration service and the instance store
     * @param \Dapr\Workflow\Runtime\CreateTaskHubRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\CreateTaskHubResponse>
     */
    public function CreateTaskHub(\Dapr\Workflow\Runtime\CreateTaskHubRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/CreateTaskHub',
            $argument,
            ['\Dapr\Workflow\Runtime\CreateTaskHubResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Deletes the resources for the orchestration service and optionally the instance store
     * @param \Dapr\Workflow\Runtime\DeleteTaskHubRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\DeleteTaskHubResponse>
     */
    public function DeleteTaskHub(\Dapr\Workflow\Runtime\DeleteTaskHubRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/DeleteTaskHub',
            $argument,
            ['\Dapr\Workflow\Runtime\DeleteTaskHubResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * sends a signal to an entity
     * @param \Dapr\Workflow\Runtime\SignalEntityRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\SignalEntityResponse>
     */
    public function SignalEntity(\Dapr\Workflow\Runtime\SignalEntityRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/SignalEntity',
            $argument,
            ['\Dapr\Workflow\Runtime\SignalEntityResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * get information about a specific entity
     * @param \Dapr\Workflow\Runtime\GetEntityRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\GetEntityResponse>
     */
    public function GetEntity(\Dapr\Workflow\Runtime\GetEntityRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/GetEntity',
            $argument,
            ['\Dapr\Workflow\Runtime\GetEntityResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * query entities
     * @param \Dapr\Workflow\Runtime\QueryEntitiesRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\QueryEntitiesResponse>
     */
    public function QueryEntities(\Dapr\Workflow\Runtime\QueryEntitiesRequest $argument, $metadata = [], $options = [])
    {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/QueryEntities',
            $argument,
            ['\Dapr\Workflow\Runtime\QueryEntitiesResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * clean entity storage
     * @param \Dapr\Workflow\Runtime\CleanEntityStorageRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\CleanEntityStorageResponse>
     */
    public function CleanEntityStorage(
        \Dapr\Workflow\Runtime\CleanEntityStorageRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/CleanEntityStorage',
            $argument,
            ['\Dapr\Workflow\Runtime\CleanEntityStorageResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Abandons a single work item
     * @param \Dapr\Workflow\Runtime\AbandonActivityTaskRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\AbandonActivityTaskResponse>
     */
    public function AbandonTaskActivityWorkItem(
        \Dapr\Workflow\Runtime\AbandonActivityTaskRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/AbandonTaskActivityWorkItem',
            $argument,
            ['\Dapr\Workflow\Runtime\AbandonActivityTaskResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Abandon an orchestration work item
     * @param \Dapr\Workflow\Runtime\AbandonOrchestrationTaskRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\AbandonOrchestrationTaskResponse>
     */
    public function AbandonTaskOrchestratorWorkItem(
        \Dapr\Workflow\Runtime\AbandonOrchestrationTaskRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/AbandonTaskOrchestratorWorkItem',
            $argument,
            ['\Dapr\Workflow\Runtime\AbandonOrchestrationTaskResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * Abandon an entity work item
     * @param \Dapr\Workflow\Runtime\AbandonEntityTaskRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\AbandonEntityTaskResponse>
     */
    public function AbandonTaskEntityWorkItem(
        \Dapr\Workflow\Runtime\AbandonEntityTaskRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/AbandonTaskEntityWorkItem',
            $argument,
            ['\Dapr\Workflow\Runtime\AbandonEntityTaskResponse', 'decode'],
            $metadata,
            $options,
        );
    }

    /**
     * "Skip" graceful termination of orchestrations
     * @param \Dapr\Workflow\Runtime\SkipGracefulOrchestrationTerminationsRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Runtime\SkipGracefulOrchestrationTerminationsResponse>
     */
    public function SkipGracefulOrchestrationTerminations(
        \Dapr\Workflow\Runtime\SkipGracefulOrchestrationTerminationsRequest $argument,
        $metadata = [],
        $options = [],
    ) {
        return $this->_simpleRequest(
            '/TaskHubSidecarService/SkipGracefulOrchestrationTerminations',
            $argument,
            ['\Dapr\Workflow\Runtime\SkipGracefulOrchestrationTerminationsResponse', 'decode'],
            $metadata,
            $options,
        );
    }
}
