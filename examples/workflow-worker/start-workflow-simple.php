<?php

declare(strict_types=1);

/**
 * Simple client script to start workflows
 *
 * This script demonstrates how to start a workflow using the simple HTTP worker.
 *
 * Usage:
 *   php start-workflow-simple.php
 *
 * Environment Variables:
 *   WORKER_HOST: Worker host (default: localhost)
 *   WORKER_PORT: Worker port (default: 8080)
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use GuzzleHttp\Client;

$workerHost = getenv('WORKER_HOST') ?: 'workflow-worker';
$workerPort = getenv('WORKER_PORT') ?: '8080';

$logger = new \Monolog\Logger('workflow-client');
$logger->pushHandler(new \Monolog\Handler\StreamHandler('php://stdout', \Monolog\Logger::INFO));

$logger->info('Simple workflow client starting', [
    'workerHost' => $workerHost,
    'workerPort' => $workerPort,
]);

// Create HTTP client
$client = new Client([
    'base_uri' => "http://{$workerHost}:{$workerPort}",
    'timeout' => 60,
]);

// Wait for worker to be ready
$logger->info('Waiting for worker to be ready...');
$maxRetries = 30;
$retryCount = 0;
while ($retryCount < $maxRetries) {
    try {
        $healthResponse = $client->get('/health');
        $healthBody = json_decode((string) $healthResponse->getBody(), true);
        if ($healthBody['status'] === 'healthy') {
            $logger->info('Worker is ready', ['health' => $healthBody]);
            break;
        }
    } catch (\Throwable $e) {
        $retryCount++;
        if ($retryCount >= $maxRetries) {
            throw new \RuntimeException('Worker did not become ready in time');
        }
        $logger->info("Waiting for worker... (attempt {$retryCount}/{$maxRetries})");
        sleep(1);
    }
}

// Prepare workflow input
$workflowInput = [
    'orderId' => 'order-' . bin2hex(random_bytes(4)),
    'customerId' => 'customer-' . bin2hex(random_bytes(4)),
    'items' => [
        ['productId' => 'prod-1', 'quantity' => 2],
        ['productId' => 'prod-2', 'quantity' => 1],
    ],
    'total' => 99.99,
];

$logger->info('Starting workflow', ['input' => $workflowInput]);

try {
    // Start workflow
    $response = $client->post('/execute', [
        'json' => [
            'workflowName' => 'OrderProcessing',
            'input' => $workflowInput,
        ],
        'headers' => [
            'Content-Type' => 'application/json',
        ],
    ]);

    $body = json_decode((string) $response->getBody(), true);

    $logger->info('Workflow completed', [
        'workflowName' => $body['workflowName'] ?? 'unknown',
        'status' => $body['status'] ?? 'unknown',
        'result' => $body['result'] ?? null,
    ]);

} catch (\Throwable $e) {
    $logger->error('Failed to start workflow', [
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
    ]);

    // Try to provide more context
    if (str_contains($e->getMessage(), 'Connection refused')) {
        $logger->warning('Worker may not be running. Make sure to start it first.');
    }

    exit(1);
}

$logger->info('Workflow client completed');
