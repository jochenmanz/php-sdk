<?php

declare(strict_types=1);

/**
 * FrankenPHP Worker Script for Dapr Workflow Execution
 *
 * This script runs as a long-lived worker in FrankenPHP, executing
 * workflow orchestrators and activities registered with the Dapr sidecar.
 *
 * Usage:
 *   frankenphp worker ./worker.php
 *
 * Environment Variables:
 *   DAPR_HOST: Dapr sidecar host (default: localhost)
 *   DAPR_GRPC_PORT: Dapr sidecar gRPC port (default: 50001)
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\Runtime\WorkflowRuntime;
use Dapr\Workflow\Runtime\WorkflowContext;
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\TaskFailedException;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

// Bootstrap application
$logger = new Logger('workflow-worker');
$logger->pushHandler(new StreamHandler('php://stderr', Logger::INFO));

$logger->info('Workflow worker starting...');

// Create workflow runtime
$runtime = new WorkflowRuntime(
    daprHost: getenv('DAPR_HOST') ?: 'localhost',
    daprPort: getenv('DAPR_GRPC_PORT') ?: '50001',
    logger: $logger,
);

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
    'host' => getenv('DAPR_HOST') ?: 'localhost',
    'port' => getenv('DAPR_GRPC_PORT') ?: '50001',
    'registeredWorkflows' => $runtime->getRegistry()->getOrchestratorNames(),
    'registeredActivities' => $runtime->getRegistry()->getActivityNames(),
]);

$runtime->start();
