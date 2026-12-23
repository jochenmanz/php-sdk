<?php

declare(strict_types=1);

/*
 * The workflows of `WorkflowIntegrationTest`, in each of the processes that serve them.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\WorkflowContext;

return new Registry()
    ->activity('Double', static fn(ActivityContext $context, int $number): int => $number * 2)
    ->activity('Where', static fn(): string => PHP_SAPI)
    ->activity('Unreliable', static function (ActivityContext $context): string {
        // Every attempt of one call has the same execution ID
        $attempts = sys_get_temp_dir() . '/dapr-attempts-' . $context->getTaskExecutionId();
        file_put_contents($attempts, 'x', FILE_APPEND);
        if (strlen((string) file_get_contents($attempts)) < 3) {
            throw new RuntimeException('not yet');
        }
        unlink($attempts);

        return 'third time';
    })
    ->activity('TooLarge', static fn(): string => str_repeat('x', 6_000_000))
    ->workflow('Everything', static function (WorkflowContext $context, array $input): Generator {
        $context->setCustomStatus('started');
        $doubled = yield $context->whenAll(array_map(
            static fn(int $number) => $context->callActivity('Double', $number),
            $input['numbers'],
        ));
        yield $context->createTimer(0.5);
        $child = yield $context->callChildWorkflow('Child', $doubled[0]);
        $retried = yield $context->callActivity('Unreliable', retryPolicy: new RetryPolicy(3, 0.1));
        $event = yield $context->waitForExternalEvent('approved');

        return compact('doubled', 'child', 'retried', 'event');
    })
    ->workflow('Child', static fn(WorkflowContext $context, int $number) => yield $context->callActivity('Double', $number))
    ->workflow('Where', static fn(WorkflowContext $context) => yield $context->callActivity('Where'))
    ->workflow('TooLarge', static fn(WorkflowContext $context) => yield $context->callActivity('TooLarge'));
