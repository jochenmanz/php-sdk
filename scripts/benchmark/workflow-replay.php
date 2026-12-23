<?php

declare(strict_types=1);

use Dapr\Workflow\Internal\History\Completed;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\History\TaskScheduled;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\WorkflowContext;

require ($argv[1] ?? dirname(__DIR__, 2)) . '/vendor/autoload.php';

// Measure one replay of a completed fan-out, with results arriving in reverse order.
foreach ([100, 200, 400, 800, 1600] as $count) {
    $ids = range(1, $count);
    $history = [
        ...array_map(static fn(int $id) => new HistoryEvent(new TaskScheduled($id, 'A')), $ids),
        ...array_map(static fn(int $id) => new HistoryEvent(new Completed($id, $id)), array_reverse($ids)),
    ];
    $run = static function (WorkflowContext $ctx) use ($ids): Generator {
        return yield $ctx->whenAll(array_map(static fn(int $id) => $ctx->callActivity('A', $id), $ids));
    };
    $executor = new OrchestrationExecutor('benchmark');
    $times = [];
    for ($sample = 0; $sample < 5; $sample++) {
        $start = hrtime(true);
        $result = $executor->execute($run, null, $history);
        $times[] = (hrtime(true) - $start) / 1e6;
        if ($result->actions[$count + 1]->result !== $ids) {
            throw new RuntimeException('Fan-out lost or reordered results');
        }
    }
    sort($times);
    printf("%4d tasks   %8.2f ms median\n", $count, $times[2]);
}
