<?php

declare(strict_types=1);

/*
 * Runs the workflow that never ends its turn in this process, like a worker; `DispatchingWorkerTest` starts it.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Testing\WorkflowTester;

$tester = new WorkflowTester(require __DIR__ . '/workflow-registry.php');
try {
    $tester->start('Endless', instanceId: 'order-1');
} finally {
    echo 'went on';
}
