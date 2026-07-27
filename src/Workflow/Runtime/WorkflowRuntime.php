<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Core workflow runtime for Dapr PHP SDK.
 *
 * This class provides a high-level API for registering and executing
 * workflow orchestrators and activities in a FrankenPHP worker environment.
 *
 * Usage:
 * ```php
 * $runtime = new WorkflowRuntime(
 *     daprHost: 'localhost',
 *     daprPort: '50001'
 * );
 *
 * // Register workflows
 * $runtime->registerWorkflow('OrderProcessing', function(WorkflowContext $ctx, $input) {
 *     $result = yield $ctx->callActivity('ProcessOrder', $input);
 *     yield $ctx->callActivity('SendConfirmation', $result);
 *     return $result;
 * });
 *
 * // Register activities
 * $runtime->registerActivity('ProcessOrder', function(ActivityContext $ctx, $input) {
 *     return ['status' => 'processed', 'orderId' => $input['orderId']];
 * });
 *
 * // Start the runtime (blocks, processes work items)
 * $runtime->start();
 * ```
 */
class WorkflowRuntime
{
    private readonly Registry $registry;
    private readonly TaskHubGrpcWorker $worker;
    private bool $running = false;

    public function __construct(
        private readonly string $daprHost = 'localhost',
        private readonly string $daprPort = '50001',
        private readonly bool $useTls = false,
        null|LoggerInterface $logger = null,
    ) {
        $logger ??= new NullLogger();
        $this->registry = new Registry();
        $this->worker = new TaskHubGrpcWorker(
            daprHost: $daprHost,
            daprPort: $daprPort,
            useTls: $useTls,
            logger: $logger,
        );
    }

    /**
     * Register a workflow orchestrator.
     *
     * @param string          $name     Workflow name
     * @param callable        $workflow Workflow function: fn(WorkflowContext $ctx, mixed $input): mixed
     */
    public function registerWorkflow(string $name, callable $workflow): void
    {
        $this->registry->addNamedOrchestrator($name, $workflow);
    }

    /**
     * Register an activity.
     *
     * @param string   $name     Activity name
     * @param callable $activity Activity function: fn(ActivityContext $ctx, mixed $input): mixed
     */
    public function registerActivity(string $name, callable $activity): void
    {
        $this->registry->addNamedActivity($name, $activity);
    }

    /**
     * Start the runtime and begin processing work items.
     *
     * This method blocks and processes workflow/activity requests from the
     * Dapr sidecar via gRPC.
     *
     * @throws \RuntimeException If required extensions are missing
     */
    public function start(): void
    {
        if ($this->running) {
            throw new \RuntimeException('Runtime is already running.');
        }

        $this->checkCapabilities();

        $this->running = true;
        $this->worker->start($this->registry);
    }

    private function checkCapabilities(): void
    {
        $missing = [];

        if (!extension_loaded('grpc')) {
            $missing[] = 'ext-grpc';
        }

        if (!extension_loaded('protobuf')) {
            $missing[] = 'ext-protobuf';
        }

        if ($missing !== []) {
            throw new \RuntimeException(
                'Workflow runtime requires: '
                . implode(', ', $missing)
                . '. '
                . 'Install with: '
                . implode(' && ', array_map(fn($ext) => "pecl install {$ext}", $missing)),
            );
        }
    }

    /**
     * Stop the runtime gracefully.
     */
    public function stop(): void
    {
        if (!$this->running) {
            return;
        }

        $this->running = false;
        $this->worker->stop();
    }

    /**
     * Check if the runtime is running.
     */
    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * Get the registry for manual registration.
     */
    public function getRegistry(): Registry
    {
        return $this->registry;
    }

    /**
     * Create a workflow runtime with default settings.
     *
     * @param array{
     *     daprHost: string,
     *     daprPort: string,
     *     useTls: bool,
     *     logger: LoggerInterface|null
     * } $options Configuration options
     */
    public static function create(array $options = []): self
    {
        return new self(
            daprHost: $options['daprHost'] ?? 'localhost',
            daprPort: $options['daprPort'] ?? '50001',
            useTls: $options['useTls'] ?? false,
            logger: $options['logger'] ?? null,
        );
    }
}
