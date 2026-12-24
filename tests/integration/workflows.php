<?php

declare(strict_types=1);

/*
 * Workflows used by `WorkflowIntegrationTest`, shared across worker and app processes.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\HistoryPropagation;
use Dapr\Workflow\PropagatedHistory;
use Dapr\Workflow\Registry;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\WorkflowContext;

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
    ->workflow('Everything', static function (WorkflowContext $context, array $input): mixed {
        $context->setCustomStatus('started');
        $doubled = $context->whenAll(array_map(
            static fn(int $number) => $context->callActivity('Double', $number),
            $input['numbers'],
        ))->await();
        $context->createTimer(0.5)->await();
        $child = $context->callChildWorkflow('Child', $doubled[0])->await();
        $retried = $context->callActivity('Unreliable', retryPolicy: new RetryPolicy(3, 0.1))->await();
        $event = $context->waitForExternalEvent('approved')->await();

        return compact('doubled', 'child', 'retried', 'event');
    })
    ->activity('AppId', static fn(): string => (string) getenv('TEST_APP'))
    ->workflow('AppId', static fn(WorkflowContext $context) => $context->callActivity('AppId')->await())
    ->workflow('AcrossApps', static function (WorkflowContext $context, string $app): mixed {
        return [
            $context->callActivity('AppId')->await(),
            $context->callActivity('AppId', appId: $app)->await(),
            $context->callChildWorkflow('AppId', appId: $app)->await(),
            $context->scheduleNewWorkflow('AppId', appId: $app),
        ];
    })
    ->workflow('Repeat', static function (WorkflowContext $context, int $left): string {
        $context->scheduleNewWorkflow('AppId', instanceId: "{$context->getInstanceId()}-{$left}");
        if ($left > 0) {
            $context->continueAsNew($left - 1);
        }

        return 'done';
    })
    ->activity('Echo', static fn(ActivityContext $_, mixed $input): mixed => $input)
    ->workflow('RandomIds', static function (WorkflowContext $context, array $pairs): array {
        $id = $context->getRandomId('payment');
        $pairs[] = [$context->callActivity('Echo', $id)->await(), $id];
        if (count($pairs) < 3) {
            $context->continueAsNew($pairs);
        }

        return $pairs;
    })
    ->activity('ReadHistory', static fn(ActivityContext $context): array => array_map(
        static fn(PropagatedHistory $history): array => [
            'app' => $history->appId,
            'instance' => $history->instanceId,
            'workflow' => $history->workflowName,
            'doubled' => $history->completionOf('Double')?->getResult(),
        ],
        $context->getPropagatedHistory(),
    ))
    ->workflow('ReadsHistory', static fn(WorkflowContext $context) => $context->callActivity(
        'ReadHistory',
        propagateHistory: HistoryPropagation::Lineage,
    )->await())
    ->workflow('SharesHistory', static function (WorkflowContext $context, string $app): mixed {
        $context->callActivity('Double', 21)->await();

        return $context->callChildWorkflow(
            'ReadsHistory',
            appId: $app,
            propagateHistory: HistoryPropagation::Lineage,
        )->await();
    })
    ->workflow('Child', static fn(WorkflowContext $context, int $number) => $context->callActivity('Double', $number)->await())
    ->workflow('Where', static fn(WorkflowContext $context) => $context->callActivity('Where')->await())
    ->workflow('TooLarge', static fn(WorkflowContext $context) => $context->callActivity('TooLarge')->await());
