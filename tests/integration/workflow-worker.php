<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\ExternalEventTimeoutException;
use Dapr\Workflow\Runtime\NonRetriableException;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\TaskFailedException;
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

$runtime->registerActivity(
    'IntegrationDouble',
    static function (ActivityContext $context, mixed $input): int {
        // Later items finish first, so the completion order is the reverse of the input order.
        usleep(max(0, 300_000 - (int) $input * 100_000));

        return (int) $input * 2;
    },
);

$runtime->registerWorkflow(
    'IntegrationManagement',
    static fn(WorkflowContext $context, mixed $input): \Generator => yield $context->callActivity(
        'IntegrationDouble',
        $input,
    ),
);

$runtime->registerWorkflow(
    'IntegrationFanOut',
    static function (WorkflowContext $context, mixed $input): \Generator {
        $tasks = [];
        foreach ($input['numbers'] as $key => $number) {
            $tasks[$key] = $context->callActivity('IntegrationDouble', $number);
        }

        return yield $context->whenAll($tasks);
    },
);

$runtime->registerWorkflow(
    'IntegrationWhenAny',
    static function (WorkflowContext $context, mixed $input): \Generator {
        $approval = $context->waitForExternalEvent('complete');
        $deadline = $context->createTimer((int) $input['timerSeconds']);

        $winner = yield $context->whenAny([$approval, $deadline]);

        return $winner === $approval ? ['winner' => 'event', 'data' => $winner->getResult()] : ['winner' => 'timer'];
    },
);

// Attempts counted per task execution ID, in this worker process. Every retry attempt must really execute, so the
// count is what the tests assert, not only the final result.
$attempts = [];

$runtime->registerActivity(
    'IntegrationFlaky',
    static function (ActivityContext $context, array $input) use (&$attempts): array {
        $id = $context->getTaskExecutionId();
        $attempts[$id] = ($attempts[$id] ?? 0) + 1;
        if ($attempts[$id] <= (int) $input['failUntil']) {
            throw new \RuntimeException("attempt {$attempts[$id]}");
        }

        return ['attempts' => $attempts[$id], 'taskExecutionId' => $id];
    },
);

$runtime->registerActivity(
    'IntegrationNonRetriable',
    static function (ActivityContext $context) use (&$attempts): never {
        $id = $context->getTaskExecutionId();
        $attempts[$id] = ($attempts[$id] ?? 0) + 1;

        throw new NonRetriableException("attempt {$attempts[$id]}");
    },
);

$runtime->registerWorkflow(
    'IntegrationRetry',
    static function (WorkflowContext $context, array $input): \Generator {
        $policy = new RetryPolicy((int) $input['maxAttempts'], firstRetryInterval: 1);
        $activity = (string) $input['activity'];

        try {
            return ['result' => yield $context->callActivity($activity, $input, retryPolicy: $policy)];
        } catch (TaskFailedException $e) {
            return [
                'failed' => [
                    'errorType' => $e->errorType,
                    'errorMessage' => $e->errorMessage,
                    'isNonRetriable' => $e->isNonRetriable,
                ],
            ];
        }
    },
);

// Executions counted per token, in this worker process. The activity inside the child fails on its first call only, so
// a parent policy that retries the child must start a second child instance to reach the result.
$childExecutions = [];

$runtime->registerActivity(
    'IntegrationFailFirst',
    static function (ActivityContext $context, array $input) use (&$childExecutions): int {
        $token = (string) $input['token'];
        $childExecutions[$token] = ($childExecutions[$token] ?? 0) + 1;
        if ($childExecutions[$token] === 1) {
            throw new \RuntimeException('first execution of ' . $token);
        }

        return $childExecutions[$token];
    },
);

$runtime->registerWorkflow(
    'IntegrationFlakyChild',
    static fn(WorkflowContext $context, array $input): \Generator => yield $context->callActivity(
        'IntegrationFailFirst',
        $input,
    ),
);

$runtime->registerWorkflow(
    'IntegrationChildRetry',
    static function (WorkflowContext $context, array $input): \Generator {
        $policy = new RetryPolicy(3, firstRetryInterval: 1);

        return ['result' => yield $context->callChildWorkflow('IntegrationFlakyChild', $input, retryPolicy: $policy)];
    },
);

$runtime->registerActivity(
    'IntegrationTaskExecutionId',
    static fn(ActivityContext $context, mixed $input): string => $context->getTaskExecutionId(),
);

$runtime->registerWorkflow(
    'IntegrationTaskExecutionId',
    static fn(WorkflowContext $context): \Generator => yield $context->callActivity('IntegrationTaskExecutionId'),
);

$runtime->start();
