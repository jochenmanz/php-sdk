<?php
// GENERATED CODE -- DO NOT EDIT!

// Original file comments:
// Copyright (c) Microsoft Corporation.
// Licensed under the MIT License.
//
namespace Dapr\Workflow\Proto;

/**
 */
class TaskHubSidecarServiceClient extends \Grpc\BaseStub {

    /**
     * @param string $hostname hostname
     * @param array $opts channel options
     * @param \Grpc\Channel $channel (optional) re-use channel object
     */
    public function __construct($hostname, $opts, $channel = null) {
        parent::__construct($hostname, $opts, $channel);
    }

    /**
     * Sends a hello request to the sidecar service.
     * @param \Google\Protobuf\GPBEmpty $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Google\Protobuf\GPBEmpty>
     */
    public function Hello(\Google\Protobuf\GPBEmpty $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/Hello',
        $argument,
        ['\Google\Protobuf\GPBEmpty', 'decode'],
        $metadata, $options);
    }

    /**
     * Starts a new workflow instance.
     * @param \Dapr\Workflow\Proto\CreateInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\CreateInstanceResponse>
     */
    public function StartInstance(\Dapr\Workflow\Proto\CreateInstanceRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/StartInstance',
        $argument,
        ['\Dapr\Workflow\Proto\CreateInstanceResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Gets the status of an existing workflow instance.
     * @param \Dapr\Workflow\Proto\GetInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\GetInstanceResponse>
     */
    public function GetInstance(\Dapr\Workflow\Proto\GetInstanceRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/GetInstance',
        $argument,
        ['\Dapr\Workflow\Proto\GetInstanceResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Waits for a workflow instance to reach a running or completion state.
     * @param \Dapr\Workflow\Proto\GetInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\GetInstanceResponse>
     */
    public function WaitForInstanceStart(\Dapr\Workflow\Proto\GetInstanceRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/WaitForInstanceStart',
        $argument,
        ['\Dapr\Workflow\Proto\GetInstanceResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Waits for a workflow instance to reach a completion state (completed, failed, terminated, etc.).
     * @param \Dapr\Workflow\Proto\GetInstanceRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\GetInstanceResponse>
     */
    public function WaitForInstanceCompletion(\Dapr\Workflow\Proto\GetInstanceRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/WaitForInstanceCompletion',
        $argument,
        ['\Dapr\Workflow\Proto\GetInstanceResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Raises an event to a running workflow instance.
     * @param \Dapr\Workflow\Proto\RaiseEventRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\RaiseEventResponse>
     */
    public function RaiseEvent(\Dapr\Workflow\Proto\RaiseEventRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/RaiseEvent',
        $argument,
        ['\Dapr\Workflow\Proto\RaiseEventResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Terminates a running workflow instance.
     * @param \Dapr\Workflow\Proto\TerminateRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\TerminateResponse>
     */
    public function TerminateInstance(\Dapr\Workflow\Proto\TerminateRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/TerminateInstance',
        $argument,
        ['\Dapr\Workflow\Proto\TerminateResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Suspends a running workflow instance.
     * @param \Dapr\Workflow\Proto\SuspendRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\SuspendResponse>
     */
    public function SuspendInstance(\Dapr\Workflow\Proto\SuspendRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/SuspendInstance',
        $argument,
        ['\Dapr\Workflow\Proto\SuspendResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Resumes a suspended workflow instance.
     * @param \Dapr\Workflow\Proto\ResumeRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\ResumeResponse>
     */
    public function ResumeInstance(\Dapr\Workflow\Proto\ResumeRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/ResumeInstance',
        $argument,
        ['\Dapr\Workflow\Proto\ResumeResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\PurgeInstancesRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\PurgeInstancesResponse>
     */
    public function PurgeInstances(\Dapr\Workflow\Proto\PurgeInstancesRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/PurgeInstances',
        $argument,
        ['\Dapr\Workflow\Proto\PurgeInstancesResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\GetWorkItemsRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\ServerStreamingCall
     */
    public function GetWorkItems(\Dapr\Workflow\Proto\GetWorkItemsRequest $argument,
      $metadata = [], $options = []) {
        return $this->_serverStreamRequest('/TaskHubSidecarService/GetWorkItems',
        $argument,
        ['\Dapr\Workflow\Proto\WorkItem', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\ActivityResponse $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\CompleteTaskResponse>
     */
    public function CompleteActivityTask(\Dapr\Workflow\Proto\ActivityResponse $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/CompleteActivityTask',
        $argument,
        ['\Dapr\Workflow\Proto\CompleteTaskResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @deprecated
     * Deprecated: Use CompleteWorkflowTask instead.
     * @param \Dapr\Workflow\Proto\WorkflowResponse $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\CompleteTaskResponse>
     */
    public function CompleteOrchestratorTask(\Dapr\Workflow\Proto\WorkflowResponse $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/CompleteOrchestratorTask',
        $argument,
        ['\Dapr\Workflow\Proto\CompleteTaskResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Completes a workflow work item.
     * @param \Dapr\Workflow\Proto\WorkflowResponse $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\CompleteTaskResponse>
     */
    public function CompleteWorkflowTask(\Dapr\Workflow\Proto\WorkflowResponse $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/CompleteWorkflowTask',
        $argument,
        ['\Dapr\Workflow\Proto\CompleteTaskResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Rerun a Workflow from a specific event ID of a workflow instance.
     * @param \Dapr\Workflow\Proto\RerunWorkflowFromEventRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\RerunWorkflowFromEventResponse>
     */
    public function RerunWorkflowFromEvent(\Dapr\Workflow\Proto\RerunWorkflowFromEventRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/RerunWorkflowFromEvent',
        $argument,
        ['\Dapr\Workflow\Proto\RerunWorkflowFromEventResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\ListInstanceIDsRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\ListInstanceIDsResponse>
     */
    public function ListInstanceIDs(\Dapr\Workflow\Proto\ListInstanceIDsRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/ListInstanceIDs',
        $argument,
        ['\Dapr\Workflow\Proto\ListInstanceIDsResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\GetInstanceHistoryRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\GetInstanceHistoryResponse>
     */
    public function GetInstanceHistory(\Dapr\Workflow\Proto\GetInstanceHistoryRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/GetInstanceHistory',
        $argument,
        ['\Dapr\Workflow\Proto\GetInstanceHistoryResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * Workflow schedules start a workflow on a cron schedule. See
     * workflow_schedule.proto.
     * @param \Dapr\Workflow\Proto\CreateWorkflowScheduleRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\CreateWorkflowScheduleResponse>
     */
    public function CreateWorkflowSchedule(\Dapr\Workflow\Proto\CreateWorkflowScheduleRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/CreateWorkflowSchedule',
        $argument,
        ['\Dapr\Workflow\Proto\CreateWorkflowScheduleResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\GetWorkflowScheduleRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\GetWorkflowScheduleResponse>
     */
    public function GetWorkflowSchedule(\Dapr\Workflow\Proto\GetWorkflowScheduleRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/GetWorkflowSchedule',
        $argument,
        ['\Dapr\Workflow\Proto\GetWorkflowScheduleResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\ListWorkflowSchedulesRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\ListWorkflowSchedulesResponse>
     */
    public function ListWorkflowSchedules(\Dapr\Workflow\Proto\ListWorkflowSchedulesRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/ListWorkflowSchedules',
        $argument,
        ['\Dapr\Workflow\Proto\ListWorkflowSchedulesResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\DeleteWorkflowScheduleRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\DeleteWorkflowScheduleResponse>
     */
    public function DeleteWorkflowSchedule(\Dapr\Workflow\Proto\DeleteWorkflowScheduleRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/DeleteWorkflowSchedule',
        $argument,
        ['\Dapr\Workflow\Proto\DeleteWorkflowScheduleResponse', 'decode'],
        $metadata, $options);
    }

    /**
     * @param \Dapr\Workflow\Proto\TriggerWorkflowScheduleRequest $argument input argument
     * @param array $metadata metadata
     * @param array $options call options
     * @return \Grpc\UnaryCall<\Dapr\Workflow\Proto\TriggerWorkflowScheduleResponse>
     */
    public function TriggerWorkflowSchedule(\Dapr\Workflow\Proto\TriggerWorkflowScheduleRequest $argument,
      $metadata = [], $options = []) {
        return $this->_simpleRequest('/TaskHubSidecarService/TriggerWorkflowSchedule',
        $argument,
        ['\Dapr\Workflow\Proto\TriggerWorkflowScheduleResponse', 'decode'],
        $metadata, $options);
    }

}
