<?php

declare(strict_types=1);

/*
 * Usage: php workflow-worker.php [URL of workflow-app.php]
 */

use Dapr\Workflow\Runtime\WorkflowWorker;

$registry = require __DIR__ . '/workflows.php';
$app = $argv[1] ?? null;
$worker = $app === null
    ? WorkflowWorker::inProcess($registry, concurrency: 4)
    : WorkflowWorker::dispatchingTo($app, concurrency: 4);
$worker->run();
