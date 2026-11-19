<?php

declare(strict_types=1);

/*
 * Starts the default workflow runtime from the environment and prints one JSON line describing how start() ended.
 * WorkflowAuthenticationIntegrationTest runs it under a deadline, so a worker that keeps serving cannot hang the
 * suite. Trailer values are base64-encoded because `-bin` trailers carry raw protobuf bytes.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Exceptions\GrpcException;
use Dapr\Workflow\Runtime\WorkflowRuntime;

$runtime = new WorkflowRuntime(
    daprHost: getenv('DAPR_HOST') ?: 'localhost',
    daprPort: getenv('DAPR_GRPC_PORT') ?: '50001',
);
$runtime->registerWorkflow('Unused', static fn(): null => null);

$started = microtime(true);
try {
    $runtime->start();
    $result = ['outcome' => 'returned'];
} catch (GrpcException $error) {
    $result = [
        'outcome' => 'rejected',
        'grpcStatus' => $error->grpcStatus,
        'details' => $error->details,
        'trailers' => array_map(static fn(array $values): array => array_map(
            base64_encode(...),
            $values,
        ), $error->metadata),
    ];
} catch (Throwable $error) {
    $result = ['outcome' => 'failed', 'class' => $error::class, 'message' => $error->getMessage()];
}

echo
    json_encode([
        ...$result,
        'elapsed' => microtime(true) - $started,
        'running' => $runtime->isRunning(),
    ], JSON_THROW_ON_ERROR),
    "\n";
