<?php

declare(strict_types=1);

/*
 * Usage: php versioned-worker.php <first|second>, the two releases of an app that changes its workflows.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use Dapr\Workflow\WorkflowWorker;

$isSecond = $argv[1] === 'second';
$version = static fn(string $version): Closure => static function (WorkflowContext $context) use ($version): mixed {
    $context->waitForExternalEvent('go')->await();

    return $context->callActivity('Echo', $version)->await();
};
$registry = new Registry()
    ->activity('Echo', static fn(ActivityContext $context, string $text): string => $text)
    ->workflow('Patched', static function (WorkflowContext $context) use ($isSecond): mixed {
        $done = [$context->callActivity('Echo', 'start')->await()];
        if ($isSecond && $context->isPatched('early')) {
            $done[] = $context->callActivity('Echo', 'early')->await();
        }
        $context->waitForExternalEvent('go')->await();
        if ($isSecond && $context->isPatched('late')) {
            $done[] = $context->callActivity('Echo', 'late')->await();
        }
        $done[] = $context->callActivity('Echo', 'end')->await();

        return $done;
    })
    ->versionedWorkflow('Versioned', $isSecond ? ['v2' => $version('v2')] : ['v1' => $version('v1')]);
WorkflowWorker::inProcess($registry)->run();
