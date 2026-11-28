<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Exceptions\GrpcException;
use Dapr\Workflow\Proto\ActivityResponse;
use Dapr\Workflow\Proto\WorkflowResponse;
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\TaskHubGrpcWorker;
use Dapr\Workflow\Runtime\WorkflowContext;
use Psr\Log\AbstractLogger;

[, $instanceId, $target, $mode] = $argv;

function recordProbeEvent(string $event): void
{
    fwrite(STDOUT, json_encode(['event' => $event, 'ns' => hrtime(true)], JSON_THROW_ON_ERROR) . "\n");
}

final class CompletionProbeWorker extends TaskHubGrpcWorker
{
    private bool $injected = false;

    public function __construct(
        private readonly string $instanceId,
        private readonly string $target,
        private readonly string $mode,
    ) {
        parent::__construct(
            daprHost: getenv('DAPR_HOST') ?: 'localhost',
            daprPort: getenv('DAPR_GRPC_PORT') ?: '50001',
            logger: new class extends AbstractLogger {
                #[\Override]
                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    if ($message === 'Opening GetWorkItems stream') {
                        recordProbeEvent('stream-open-attempt');
                    }
                }
            },
        );
    }

    #[\Override]
    protected function sendActivityResponse(ActivityResponse $response): void
    {
        $this->complete('activity', $response->getInstanceId(), fn() => parent::sendActivityResponse($response));
    }

    #[\Override]
    protected function sendWorkflowResponse(WorkflowResponse $response): void
    {
        $this->complete('orchestration', $response->getInstanceId(), fn() => parent::sendWorkflowResponse($response));
    }

    private function complete(string $target, string $instanceId, Closure $send): void
    {
        if ($this->injected || $target !== $this->target || $instanceId !== $this->instanceId) {
            $send();
            return;
        }

        $this->injected = true;
        if ($this->mode === 'after-ack') {
            // The real unary RPC must return OK before the worker sees the simulated transport failure.
            $send();
            recordProbeEvent('completion-acknowledged');
        }
        recordProbeEvent('fault-injected');
        throw new GrpcException(14, 'Injected completion transport failure');
    }
}

$registry = new Registry();
$activityRuns = 0;
$orchestrationRuns = 0;
$registry->addNamedActivity('CompletionProbeActivity', static function (ActivityContext $context) use (
    &$activityRuns,
): int {
    recordProbeEvent('activity-body');
    return ++$activityRuns;
});
$registry->addNamedOrchestrator('CompletionProbeWithActivity', static function (WorkflowContext $context): Generator {
    recordProbeEvent('orchestration-body');
    return yield $context->callActivity('CompletionProbeActivity');
});
$registry->addNamedOrchestrator('CompletionProbeOrchestration', static function () use (&$orchestrationRuns): int {
    recordProbeEvent('orchestration-body');
    return ++$orchestrationRuns;
});
$registry->addNamedOrchestrator('CompletionProbeBarrier', static function (): int {
    recordProbeEvent('barrier-body');
    return 1;
});

new CompletionProbeWorker($instanceId, $target, $mode)->start($registry);
