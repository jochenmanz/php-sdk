<?php

require_once __DIR__.'/vendor/autoload.php';

$app = \Dapr\App::create();
$client = $app->Container->get(\Dapr\Client\DaprClient::class);

echo "=== Dapr Workflow Example ===\n\n";

// Start a workflow
echo "1. Starting workflow...\n";
$instanceId = $client->startWorkflow(
    workflowName: 'OrderProcessingWorkflow',
    input: ['orderId' => 123, 'product' => 'Widget', 'quantity' => 5],
    instanceId: 'order-workflow-123'
);
echo "   Started workflow with instance ID: {$instanceId}\n\n";

// Get workflow status
echo "2. Getting workflow status...\n";
$status = $client->getWorkflowState($instanceId);
echo "   Workflow: {$status->workflowName}\n";
echo "   Status: {$status->runtimeStatus->value}\n";
echo "   Created: {$status->createdAt->format('Y-m-d H:i:s')}\n\n";

// Pause workflow
echo "3. Pausing workflow...\n";
$client->pauseWorkflow($instanceId);
echo "   Workflow paused\n\n";

// Get status after pause
$status = $client->getWorkflowState($instanceId);
echo "   Status after pause: {$status->runtimeStatus->value}\n\n";

// Resume workflow
echo "4. Resuming workflow...\n";
$client->resumeWorkflow($instanceId);
echo "   Workflow resumed\n\n";

// Raise event
echo "5. Raising approval event...\n";
$client->raiseWorkflowEvent(
    instanceId: $instanceId,
    eventName: 'approval_received',
    eventData: ['approved' => true, 'approver' => 'admin', 'timestamp' => date('c')]
);
echo "   Approval event raised\n\n";

// Terminate workflow
echo "6. Terminating workflow...\n";
$client->terminateWorkflow($instanceId);
echo "   Workflow terminated\n\n";

// Get status after termination
$status = $client->getWorkflowState($instanceId);
echo "   Status after termination: {$status->runtimeStatus->value}\n\n";

// Purge workflow
echo "7. Purging workflow...\n";
$client->purgeWorkflow($instanceId);
echo "   Workflow purged\n\n";

echo "=== Example completed ===\n";
