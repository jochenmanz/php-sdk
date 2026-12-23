<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Workflow\WorkflowStatus;

$client = DaprClient::create(timeout: 5.0, connectTimeout: 1.0);
$client->sidecar->awaitSidecarStarted(maxRetries: 60);
$handler = $client->workflow;

echo "=== Dapr Workflow Example ===\n\n";

echo "1. Starting workflow...\n";
$instanceId = $handler->scheduleNewWorkflow(
    workflowName: 'ApprovalWorkflow',
    input: ['documentId' => 'demo-123', 'waitForFinish' => true],
);
echo "   Started workflow with instance ID: {$instanceId}\n\n";

echo "2. Getting workflow status...\n";
$status = $handler->waitForWorkflowStart($instanceId);
if ($status->runtimeStatus !== WorkflowStatus::RUNNING) {
    throw new \RuntimeException("Expected a running workflow, got {$status->runtimeStatus->value}");
}
echo "   Workflow: {$status->workflowName}\n";
echo "   Status: {$status->runtimeStatus->value}\n";
echo "   Created: {$status->createdAt->format('Y-m-d H:i:s')}\n\n";

echo "3. Pausing workflow...\n";
$handler->suspendWorkflow($instanceId);
echo "   Workflow paused\n\n";

echo "4. Resuming workflow...\n";
$handler->resumeWorkflow($instanceId);
echo "   Workflow resumed\n\n";

echo "5. Raising approval event...\n";
$handler->raiseEvent(
    instanceId: $instanceId,
    eventName: 'approval',
    eventData: ['approved' => true, 'approver' => 'admin', 'timestamp' => date('c')]
);
echo "   Approval event raised\n\n";

echo "6. Terminating workflow...\n";
$handler->terminateWorkflow($instanceId);
echo "   Workflow terminated\n\n";

$status = $handler->waitForWorkflowCompletion($instanceId, timeoutSeconds: 60);
if ($status->runtimeStatus !== WorkflowStatus::TERMINATED) {
    throw new \RuntimeException("Expected a terminated workflow, got {$status->runtimeStatus->value}");
}
echo "   Status after termination: {$status->runtimeStatus->value}\n\n";

echo "7. Reading the history...\n";
$history = $handler->getHistory($instanceId);
foreach ($history as $event) {
    echo "   {$event->type} {$event->name}\n";
}
echo "\n";

echo "8. Running the workflow again from its first activity...\n";
$assigned = array_find($history, static fn($event): bool => $event->type === 'taskScheduled');
$secondId = $handler->rerun($instanceId, $assigned->id);
$handler->waitForWorkflowStart($secondId);
$handler->raiseEvent($secondId, 'approval', ['approved' => true]);
$handler->raiseEvent($secondId, 'finish');
$status = $handler->waitForWorkflowCompletion($secondId, timeoutSeconds: 60);
if ($status->runtimeStatus !== WorkflowStatus::COMPLETED) {
    throw new \RuntimeException("Expected a completed workflow, got {$status->runtimeStatus->value}");
}
echo "   Workflow {$secondId} completed\n\n";

echo "9. Purging both workflows...\n";
$handler->purgeWorkflow($instanceId);
$handler->purgeWorkflow($secondId);
echo "   Workflows purged\n\n";

echo "=== Example completed ===\n";
