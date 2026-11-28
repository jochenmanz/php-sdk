<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Workflow\WorkflowStatus;

$client = DaprClient::create(timeout: 5.0, connectTimeout: 1.0);
$client->sidecar->awaitSidecarStarted(maxRetries: 60);
$handler = $client->workflow;

echo "=== Dapr Workflow Example ===\n\n";

// Start a workflow
echo "1. Starting workflow...\n";
$instanceId = $handler->scheduleNewWorkflow(
    workflowName: 'ApprovalWorkflow',
    input: ['documentId' => 'demo-123', 'waitForFinish' => true],
);
echo "   Started workflow with instance ID: {$instanceId}\n\n";

// Get workflow status
echo "2. Getting workflow status...\n";
$status = $handler->waitForWorkflowStart($instanceId);
if ($status->runtimeStatus !== WorkflowStatus::RUNNING) {
    throw new \RuntimeException("Expected a running workflow, got {$status->runtimeStatus->value}");
}
echo "   Workflow: {$status->workflowName}\n";
echo "   Status: {$status->runtimeStatus->value}\n";
echo "   Created: {$status->createdAt->format('Y-m-d H:i:s')}\n\n";

// Pause workflow
echo "3. Pausing workflow...\n";
$handler->suspendWorkflow($instanceId);
echo "   Workflow paused\n\n";

// Resume workflow
echo "4. Resuming workflow...\n";
$handler->resumeWorkflow($instanceId);
echo "   Workflow resumed\n\n";

// Raise event
echo "5. Raising approval event...\n";
$handler->raiseEvent(
    instanceId: $instanceId,
    eventName: 'approval',
    eventData: ['approved' => true, 'approver' => 'admin', 'timestamp' => date('c')]
);
echo "   Approval event raised\n\n";

// Terminate workflow
echo "6. Terminating workflow...\n";
$handler->terminateWorkflow($instanceId);
echo "   Workflow terminated\n\n";

// Get status after termination
$status = $handler->waitForWorkflowCompletion($instanceId, timeoutSeconds: 60);
if ($status->runtimeStatus !== WorkflowStatus::TERMINATED) {
    throw new \RuntimeException("Expected a terminated workflow, got {$status->runtimeStatus->value}");
}
echo "   Status after termination: {$status->runtimeStatus->value}\n\n";

// Purge workflow
echo "7. Purging workflow...\n";
$handler->purgeWorkflow($instanceId);
echo "   Workflow purged\n\n";

echo "=== Example completed ===\n";
