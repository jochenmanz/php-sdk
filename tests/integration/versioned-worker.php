<?php

declare(strict_types=1);

/*
 * Usage: php versioned-worker.php <first|second>, the two releases of an app that changes its workflows.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowContext;
use Dapr\Workflow\Runtime\WorkflowWorker;

$isSecond = $argv[1] === 'second';
$version = static fn(string $version): Closure => static function (WorkflowContext $context) use ($version): Generator {
    yield $context->waitForExternalEvent('go');

    return yield $context->callActivity('Echo', $version);
};
$registry = new Registry()
    ->activity('Echo', static fn(ActivityContext $context, string $text): string => $text)
    ->workflow('Patched', static function (WorkflowContext $context) use ($isSecond): Generator {
        $done = [yield $context->callActivity('Echo', 'start')];
        if ($isSecond && $context->isPatched('early')) {
            $done[] = yield $context->callActivity('Echo', 'early');
        }
        yield $context->waitForExternalEvent('go');
        if ($isSecond && $context->isPatched('late')) {
            $done[] = yield $context->callActivity('Echo', 'late');
        }
        $done[] = yield $context->callActivity('Echo', 'end');

        return $done;
    })
    ->versionedWorkflow('Versioned', $isSecond ? ['v2' => $version('v2')] : ['v1' => $version('v1')]);
WorkflowWorker::inProcess($registry)->run();
