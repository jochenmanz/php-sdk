<?php

declare(strict_types=1);

/**
 * CLI worker for Dapr workflow execution.
 *
 * This script runs as a long-lived PHP process, executing
 * workflow orchestrators and activities registered with the Dapr sidecar.
 *
 * Usage:
 *   php worker.php
 *
 * Environment Variables:
 *   DAPR_GRPC_ENDPOINT: Sidecar endpoint (default: localhost:50001)
 *   DAPR_GRPC_PORT: Dapr sidecar gRPC port (default: 50001)
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\Runtime\WorkflowRuntime;
use Dapr\Workflow\Runtime\WorkflowContext;
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\NonRetriableException;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\TaskFailedException;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

// Bootstrap application
$logger = new Logger('workflow-worker');
$logger->pushHandler(new StreamHandler('php://stderr', Logger::INFO));

$logger->info('Workflow worker starting...');

// Create workflow runtime
$runtime = new WorkflowRuntime(logger: $logger);

$runtime->registerWorkflow('ApprovalWorkflow', function (WorkflowContext $ctx, mixed $input) {
    $approval = yield $ctx->waitForExternalEvent('approval');
    if (($input['waitForFinish'] ?? false) === true) {
        yield $ctx->waitForExternalEvent('finish');
    }

    return ['documentId' => $input['documentId'] ?? null, 'approved' => ($approval['approved'] ?? false) === true];
});

// Register workflow: Simple Order Processing
$runtime->registerWorkflow('OrderProcessing', function (WorkflowContext $ctx, mixed $input) use ($logger) {
    $logger->info('Starting order processing workflow', ['input' => $input]);

    // Step 1: Validate order
    $validatedOrder = yield $ctx->callActivity('ValidateOrder', $input);
    $logger->info('Order validated', ['orderId' => $validatedOrder['orderId'] ?? 'unknown']);

    // Step 2: Process payment
    $paymentResult = yield $ctx->callActivity('ProcessPayment', $validatedOrder);
    $logger->info('Payment processed', ['paymentId' => $paymentResult['paymentId'] ?? 'unknown']);

    // Step 3: Ship order
    $shipment = yield $ctx->callActivity('ShipOrder', [
        'orderId' => $validatedOrder['orderId'] ?? 'unknown',
        'payment' => $paymentResult,
    ]);

    // Step 4: Send confirmation
    yield $ctx->callActivity('SendConfirmation', [
        'orderId' => $validatedOrder['orderId'] ?? 'unknown',
        'payment' => $paymentResult,
        'shipment' => $shipment,
    ]);

    $logger->info('Order processing completed', ['orderId' => $validatedOrder['orderId'] ?? 'unknown']);

    return [
        'status' => 'completed',
        'orderId' => $validatedOrder['orderId'] ?? 'unknown',
        'paymentId' => $paymentResult['paymentId'] ?? 'unknown',
        'shipmentId' => $shipment['shipmentId'] ?? 'unknown',
    ];
});

// Register workflow: Batch shipping (fan-out/fan-in)
//
// Every order is shipped in parallel. whenAll() resolves to the shipments keyed like the input,
// and fails with the first failure in history order. Input: {"orders": {"A-1": {...}, "B-7": {...}}}
$runtime->registerWorkflow('BatchShipping', function (WorkflowContext $ctx, mixed $input) use ($logger) {
    $shipments = [];
    foreach ($input['orders'] ?? [] as $orderId => $order) {
        $shipments[$orderId] = $ctx->callActivity('ShipOrder', ['orderId' => $orderId, ...$order]);
    }

    try {
        $receipts = yield $ctx->whenAll($shipments);
    } catch (TaskFailedException $e) {
        $logger->error('A shipment failed', ['activity' => $e->taskName, 'error' => $e->errorType]);

        return ['status' => 'failed', 'error' => $e->getMessage()];
    }

    return ['status' => 'completed', 'shipments' => $receipts];
});

// Register workflow: Retry with exponential backoff
//
// A failed attempt is retried on a durable timer: 1s, 2s, 4s, ... capped at 10s, at most `maxAttempts` executions
// within 60s. The predicate runs again on every replay, so it only looks at the exception. A NonRetriableException
// from the activity stops the retries whatever the policy says. Input: {"taskId": "task-123", "failFirst": 2}
$runtime->registerWorkflow('RetryWorkflow', function (WorkflowContext $ctx, mixed $input) use ($logger) {
    $policy = new RetryPolicy(
        maxAttempts: (int) ($input['maxAttempts'] ?? 4),
        firstRetryInterval: 1,
        backoffCoefficient: 2.0,
        maxRetryInterval: 10,
        retryTimeout: 60,
        handle: static fn(TaskFailedException $e): bool => $e->errorType !== \InvalidArgumentException::class,
    );

    try {
        $result = yield $ctx->callActivity('FailableActivity', $input, retryPolicy: $policy);
    } catch (TaskFailedException $e) {
        $logger->error('Giving up', ['error' => $e->getMessage(), 'nonRetriable' => $e->isNonRetriable]);

        return ['status' => 'failed', 'error' => $e->getMessage()];
    }

    return ['status' => 'completed', ...$result];
});

// Register activity: FailableActivity
//
// Fails on its first `failFirst` attempts. The task execution ID is the same on every attempt of one call, so it keys
// the attempt counter (kept in this process only, as a demonstration). A real activity would use it as the
// idempotency key for its side effect.
$attempts = [];
$runtime->registerActivity(
    'FailableActivity',
    function (ActivityContext $ctx, mixed $input) use ($logger, &$attempts) {
        if (!isset($input['taskId'])) {
            throw new NonRetriableException('taskId is required; retrying cannot help.');
        }

        $key = $ctx->getTaskExecutionId();
        $attempts[$key] = ($attempts[$key] ?? 0) + 1;
        $logger->info('Running failable activity', ['taskId' => $input['taskId'], 'attempt' => $attempts[$key]]);

        if ($attempts[$key] <= (int) ($input['failFirst'] ?? 2)) {
            throw new \RuntimeException("Attempt {$attempts[$key]} failed");
        }

        return ['taskId' => $input['taskId'], 'attempts' => $attempts[$key]];
    },
);

// Register activity: ValidateOrder
$runtime->registerActivity('ValidateOrder', function (ActivityContext $ctx, mixed $input) use ($logger) {
    $orderId = $input['orderId'] ?? 'unknown';
    $logger->info('Validating order', ['orderId' => $orderId]);

    // Simulate validation
    sleep(1);

    return [
        'orderId' => $orderId,
        'customerId' => $input['customerId'] ?? 'customer-123',
        'items' => $input['items'] ?? [],
        'total' => $input['total'] ?? 0,
        'validated' => true,
    ];
});

// Register activity: ProcessPayment
$runtime->registerActivity('ProcessPayment', function (ActivityContext $ctx, mixed $input) use ($logger) {
    $orderId = $input['orderId'] ?? 'unknown';
    $logger->info('Processing payment', ['orderId' => $orderId]);

    // Simulate payment processing
    sleep(2);

    return [
        'paymentId' => 'pay_' . bin2hex(random_bytes(8)),
        'orderId' => $orderId,
        'amount' => $input['total'] ?? 0,
        'status' => 'completed',
    ];
});

// Register activity: ShipOrder
$runtime->registerActivity('ShipOrder', function (ActivityContext $ctx, mixed $input) use ($logger) {
    $orderId = $input['orderId'] ?? 'unknown';
    $logger->info('Shipping order', ['orderId' => $orderId]);

    // Simulate shipping
    sleep(1);

    return [
        'shipmentId' => 'ship_' . bin2hex(random_bytes(8)),
        'orderId' => $orderId,
        'trackingNumber' => 'TRK' . mt_rand(100000, 999999),
        'carrier' => 'DHL',
        'status' => 'shipped',
    ];
});

// Register activity: SendConfirmation
$runtime->registerActivity('SendConfirmation', function (ActivityContext $ctx, mixed $input) use ($logger) {
    $orderId = $input['orderId'] ?? 'unknown';
    $logger->info('Sending confirmation', ['orderId' => $orderId]);

    // Simulate sending confirmation email
    sleep(1);

    return [
        'emailSent' => true,
        'orderId' => $orderId,
        'timestamp' => date('c'),
    ];
});

$logger->info('Workflow worker ready', [
    'registeredWorkflows' => $runtime->getRegistry()->getOrchestratorNames(),
    'registeredActivities' => $runtime->getRegistry()->getActivityNames(),
]);

$runtime->start();
