<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\Runtime\ExternalEventTimeoutException;
use Dapr\Workflow\Runtime\WorkflowContext;
use Dapr\Workflow\Runtime\WorkflowRuntime;

$runtime = new WorkflowRuntime(
    daprHost: getenv('DAPR_HOST') ?: 'localhost',
    daprPort: getenv('DAPR_GRPC_PORT') ?: '50001',
);

$runtime->registerWorkflow(
    'IntegrationWaitForEvent',
    static fn(WorkflowContext $context): \Generator => yield $context->waitForExternalEvent('complete'),
);

$runtime->registerWorkflow(
    'IntegrationWaitWithTimeout',
    static function (WorkflowContext $context): \Generator {
        try {
            $event = yield $context->waitForExternalEvent('complete', timeoutSeconds: 2);
            return ['event' => $event];
        } catch (ExternalEventTimeoutException) {
            return ['timedOut' => true];
        }
    },
);

$runtime->registerWorkflow(
    'IntegrationWaitWithEventTimeout',
    static function (WorkflowContext $context): \Generator {
        try {
            $event = yield $context->waitForExternalEvent('complete', timeoutSeconds: 15);
            return ['event' => $event];
        } catch (ExternalEventTimeoutException) {
            return ['timedOut' => true];
        }
    },
);

$runtime->registerWorkflow(
    'IntegrationChild',
    static fn(WorkflowContext $context, mixed $input): array => ['child' => $input],
);

$runtime->registerWorkflow(
    'IntegrationParent',
    static function (WorkflowContext $context, mixed $input): \Generator {
        $childResult = yield $context->callChildWorkflow('IntegrationChild', $input);
        return ['parent' => $childResult];
    },
);

$runtime->start();
