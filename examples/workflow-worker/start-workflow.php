<?php

declare(strict_types=1);

/**
 * Client script to start workflows via Dapr gRPC API
 *
 * This script demonstrates how to start a workflow using the gRPC
 * TaskHubSidecarService client.
 *
 * Usage:
 *   php start-workflow.php [OrderProcessing|BatchShipping|RetryWorkflow]
 *
 * Environment Variables:
 *   DAPR_HOST: Dapr sidecar host (default: localhost)
 *   DAPR_GRPC_PORT: Dapr sidecar gRPC port (default: 50001)
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\Proto\CreateInstanceRequest;
use Dapr\Workflow\Proto\GetInstanceRequest;
use Dapr\Workflow\Proto\TaskHubSidecarServiceClient;
use Dapr\Workflow\Proto\OrchestrationStatus;
use Google\Protobuf\StringValue;

$daprHost = getenv('DAPR_HOST') ?: 'localhost';
$daprGrpcPort = getenv('DAPR_GRPC_PORT') ?: '50001';

$logger = new \Monolog\Logger('workflow-client');
$logger->pushHandler(new \Monolog\Handler\StreamHandler('php://stdout', \Monolog\Logger::INFO));

$logger->info('Workflow gRPC client starting', [
    'host' => $daprHost,
    'port' => $daprGrpcPort,
]);

try {
    $client = new TaskHubSidecarServiceClient($daprHost . ':' . $daprGrpcPort, [
        'grpc.keepalive_time_ms' => 60000,
        'grpc.keepalive_timeout_ms' => 20000,
    ]);

    // Hello check
    $logger->debug('Sending Hello to sidecar');
    $helloCall = $client->Hello(new \Google\Protobuf\GPBEmpty());
    $helloCall->wait();
    $logger->info('Sidecar is reachable');

    // Prepare workflow input
    $workflowName = $argv[1] ?? 'OrderProcessing';
    $workflowInput = match ($workflowName) {
        'BatchShipping' => [
            'orders' => [
                'A-1' => ['items' => [['productId' => 'prod-1', 'quantity' => 2]]],
                'B-7' => ['items' => [['productId' => 'prod-2', 'quantity' => 1]]],
                'C-3' => ['items' => [['productId' => 'prod-3', 'quantity' => 5]]],
            ],
        ],
        'RetryWorkflow' => ['taskId' => 'task-' . bin2hex(random_bytes(4)), 'failFirst' => 2],
        default => [
            'orderId' => 'order-' . bin2hex(random_bytes(4)),
            'customerId' => 'customer-' . bin2hex(random_bytes(4)),
            'items' => [
                ['productId' => 'prod-1', 'quantity' => 2],
                ['productId' => 'prod-2', 'quantity' => 1],
            ],
            'total' => 99.99,
        ],
    };

    // Start workflow via gRPC
    $inputWrapper = new StringValue();
    $inputWrapper->setValue(json_encode($workflowInput));

    $startRequest = new CreateInstanceRequest();
    $startRequest->setInstanceId('wf-' . bin2hex(random_bytes(8)));
    $startRequest->setName($workflowName);
    $startRequest->setInput($inputWrapper);

    $logger->info('Starting workflow', [
        'instanceId' => $startRequest->getInstanceId(),
        'workflowName' => $workflowName,
        'input' => $workflowInput,
    ]);

    $startCall = $client->StartInstance($startRequest);
    [$startResponse, $status] = $startCall->wait();

    if ($status->code !== \Grpc\STATUS_OK) {
        throw new \RuntimeException("StartInstance failed: {$status->code} {$status->details}");
    }

    $instanceId = $startResponse->getInstanceId();
    $logger->info('Workflow started', ['instanceId' => $instanceId]);

    // Wait and check status
    $logger->info('Waiting 3 seconds before checking status...');
    sleep(3);

    $getRequest = new GetInstanceRequest();
    $getRequest->setInstanceId($instanceId);
    $getRequest->setGetInputsAndOutputs(true);

    $getStatusCall = $client->GetInstance($getRequest);
    [$getStatusResponse, $getStatus] = $getStatusCall->wait();

    if ($getStatus->code !== \Grpc\STATUS_OK) {
        throw new \RuntimeException("GetInstance failed: {$getStatus->code} {$getStatus->details}");
    }

    if ($getStatusResponse->getExists()) {
        $state = $getStatusResponse->getOrchestrationState();
        $logger->info('Workflow state', [
            'instanceId' => $state->getInstanceId(),
            'name' => $state->getName(),
            'status' => OrchestrationStatus::name($state->getWorkflowStatus()),
            'input' => $state->getInputUnwrapped(),
            'output' => $state->getOutputUnwrapped(),
            'customStatus' => $state->getCustomStatusUnwrapped(),
        ]);
    } else {
        $logger->warning('Workflow instance not found', ['instanceId' => $instanceId]);
    }

    $logger->info('Workflow gRPC client completed');
} catch (\Throwable $e) {
    $logger->error('Failed to start workflow', [
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
    ]);

    if (str_contains($e->getMessage(), 'Connection refused')) {
        $logger->warning('Dapr sidecar may not be running. Make sure to start it first.');
    }

    exit(1);
}
