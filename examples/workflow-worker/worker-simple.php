<?php

declare(strict_types=1);

/**
 * Simple HTTP Worker for Dapr Workflow Execution
 *
 * This script demonstrates a simple workflow worker using HTTP API.
 * It registers workflows and activities, and provides a simple HTTP server
 * to receive workflow requests.
 *
 * Usage:
 *   php worker-simple.php
 *
 * Environment Variables:
 *   DAPR_HOST: Dapr sidecar host (default: localhost)
 *   DAPR_HTTP_PORT: Dapr sidecar HTTP port (default: 3500)
 *   WORKER_PORT: Worker HTTP port (default: 8080)
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use GuzzleHttp\Client;

$daprHost = getenv('DAPR_HOST') ?: 'localhost';
$daprHttpPort = getenv('DAPR_HTTP_PORT') ?: '3500';
$workerPort = getenv('WORKER_PORT') ?: '8080';

$logger = new \Monolog\Logger('workflow-worker');
$logger->pushHandler(new \Monolog\Handler\StreamHandler('php://stdout', \Monolog\Logger::INFO));

$logger->info('Simple workflow worker starting', [
    'daprHost' => $daprHost,
    'daprHttpPort' => $daprHttpPort,
    'workerPort' => $workerPort,
]);

// Create HTTP client for Dapr communication
$daprClient = new Client([
    'base_uri' => "http://{$daprHost}:{$daprHttpPort}",
    'timeout' => 30,
]);

// Simple workflow registry
$workflows = [];
$activities = [];

// Register workflow: OrderProcessing
$workflows['OrderProcessing'] = function (array $input) use ($logger, &$activities) {
    $logger->info('Starting order processing workflow', ['input' => $input]);

    // Step 1: Validate order
    $validatedOrder = $activities['ValidateOrder']($input);
    $logger->info('Order validated', ['orderId' => $validatedOrder['orderId']]);

    // Step 2: Process payment
    $paymentResult = $activities['ProcessPayment']($validatedOrder);
    $logger->info('Payment processed', ['paymentId' => $paymentResult['paymentId']]);

    // Step 3: Ship order
    $shipment = $activities['ShipOrder']([
        'orderId' => $validatedOrder['orderId'],
        'payment' => $paymentResult,
    ]);

    // Step 4: Send confirmation
    $activities['SendConfirmation']([
        'orderId' => $validatedOrder['orderId'],
        'payment' => $paymentResult,
        'shipment' => $shipment,
    ]);

    $logger->info('Order processing completed', ['orderId' => $validatedOrder['orderId']]);

    return [
        'status' => 'completed',
        'orderId' => $validatedOrder['orderId'],
        'paymentId' => $paymentResult['paymentId'],
        'shipmentId' => $shipment['shipmentId'],
    ];
};

// Register activity: ValidateOrder
$activities['ValidateOrder'] = function (array $input) use ($logger) {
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
};

// Register activity: ProcessPayment
$activities['ProcessPayment'] = function (array $input) use ($logger) {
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
};

// Register activity: ShipOrder
$activities['ShipOrder'] = function (array $input) use ($logger) {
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
};

// Register activity: SendConfirmation
$activities['SendConfirmation'] = function (array $input) use ($logger) {
    $orderId = $input['orderId'] ?? 'unknown';
    $logger->info('Sending confirmation', ['orderId' => $orderId]);

    // Simulate sending confirmation email
    sleep(1);

    return [
        'emailSent' => true,
        'orderId' => $orderId,
        'timestamp' => date('c'),
    ];
};

$logger->info('Workflow worker ready', [
    'registeredWorkflows' => array_keys($workflows),
    'registeredActivities' => array_keys($activities),
]);

// Start a simple HTTP server to receive workflow requests
$server = stream_socket_server("tcp://0.0.0.0:{$workerPort}", $errno, $errstr);

if (!$server) {
    $logger->error('Failed to create server', ['error' => $errstr]);
    exit(1);
}

$logger->info('HTTP server started', ['port' => $workerPort]);

while (true) {
    $client = @stream_socket_accept($server);
    if (!$client) {
        continue;
    }

    // Read HTTP request
    $request = '';
    while (true) {
        $line = fgets($client);
        if ($line === false || $line === "\r\n" || $line === "\n") {
            break;
        }
        $request .= $line;
    }

    // Parse request
    $requestLines = explode("\r\n", $request);
    $requestLine = $requestLines[0] ?? '';
    preg_match('/^(GET|POST|PUT|DELETE)\s+([^\s]+)\s+HTTP\/\d+\.\d+$/', $requestLine, $matches);

    $method = $matches[1] ?? '';
    $path = $matches[2] ?? '';

    $logger->info('Received request', ['method' => $method, 'path' => $path]);

    // Handle health check
    if ($path === '/health' && $method === 'GET') {
        $response = [
            'status' => 'healthy',
            'workflows' => array_keys($workflows),
            'activities' => array_keys($activities),
        ];

        $body = json_encode($response);
        $responseHeader = "HTTP/1.1 200 OK\r\n";
        $responseHeader .= "Content-Type: application/json\r\n";
        $responseHeader .= "Content-Length: " . strlen($body) . "\r\n";
        $responseHeader .= "\r\n";

        fwrite($client, $responseHeader . $body);
        fclose($client);
        continue;
    }

    // Handle workflow execution
    if ($path === '/execute' && $method === 'POST') {
        // Read request body
        $contentLength = 0;
        foreach ($requestLines as $line) {
            if (stripos($line, 'Content-Length:') === 0) {
                $contentLength = (int) trim(substr($line, 16));
                break;
            }
        }

        $body = '';
        if ($contentLength > 0) {
            $body = fread($client, $contentLength);
        }

        $data = json_decode($body, true);
        $workflowName = $data['workflowName'] ?? '';
        $input = $data['input'] ?? [];

        if (!isset($workflows[$workflowName])) {
            $response = [
                'error' => "Workflow '$workflowName' not found",
                'availableWorkflows' => array_keys($workflows),
            ];

            $body = json_encode($response);
            $responseHeader = "HTTP/1.1 404 Not Found\r\n";
            $responseHeader .= "Content-Type: application/json\r\n";
            $responseHeader .= "Content-Length: " . strlen($body) . "\r\n";
            $responseHeader .= "\r\n";

            fwrite($client, $responseHeader . $body);
            fclose($client);
            continue;
        }

        // Execute workflow
        try {
            $result = $workflows[$workflowName]($input);

            $response = [
                'status' => 'completed',
                'workflowName' => $workflowName,
                'result' => $result,
            ];

            $body = json_encode($response);
            $responseHeader = "HTTP/1.1 200 OK\r\n";
            $responseHeader .= "Content-Type: application/json\r\n";
            $responseHeader .= "Content-Length: " . strlen($body) . "\r\n";
            $responseHeader .= "\r\n";

            fwrite($client, $responseHeader . $body);
        } catch (\Throwable $e) {
            $response = [
                'error' => $e->getMessage(),
                'workflowName' => $workflowName,
            ];

            $body = json_encode($response);
            $responseHeader = "HTTP/1.1 500 Internal Server Error\r\n";
            $responseHeader .= "Content-Type: application/json\r\n";
            $responseHeader .= "Content-Length: " . strlen($body) . "\r\n";
            $responseHeader .= "\r\n";

            fwrite($client, $responseHeader . $body);
        }

        fclose($client);
        continue;
    }

    // Handle unknown routes
    $response = [
        'error' => 'Not found',
        'availableEndpoints' => [
            'GET /health',
            'POST /execute',
        ],
    ];

    $body = json_encode($response);
    $responseHeader = "HTTP/1.1 404 Not Found\r\n";
    $responseHeader .= "Content-Type: application/json\r\n";
    $responseHeader .= "Content-Length: " . strlen($body) . "\r\n";
    $responseHeader .= "\r\n";

    fwrite($client, $responseHeader . $body);
    fclose($client);
}
