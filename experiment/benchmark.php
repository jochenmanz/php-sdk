<?php
// Check 4: php experiment/benchmark.php [samples] [folder of an unchanged main with vendor/]
// Time and memory of one turn: the workflow replays N finished activities one after the other, asks for the next and waits.
// Every sample is a process of its own, and the variants take turns, so that load on the machine hits all of them.
declare(strict_types=1);

use Dapr\Workflow\Internal\History as H;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\WorkflowContext;

if (($argv[1] ?? '') === 'one') {
    [, , $root, $style, $steps] = $argv;
    require "$root/vendor/autoload.php";
    $steps = (int) $steps;
    $workflow = match ($style) {
        'yield' => static function (WorkflowContext $c) use ($steps): Generator {
            for ($i = 0; $i <= $steps; $i++) { $last = yield $c->callActivity('Step', $i); }
            return $last;
        },
        'typed' => static function (WorkflowContext $c) use ($steps): Generator {
            for ($i = 0; $i <= $steps; $i++) { $task = $c->callActivity('Step', $i); $last = yield from method_exists($task, 'yielded') ? $task->yielded() : $task->await(); }
            return $last;
        },
        'fiber' => static function (WorkflowContext $c) use ($steps): mixed {
            for ($i = 0; $i <= $steps; $i++) { $last = $c->callActivity('Step', $i)->await(); }
            return $last;
        },
    };
    $time = new DateTimeImmutable('@1800000000');
    $past = [new H\HistoryEvent(new H\WorkflowStarted(), $time), new H\HistoryEvent(new H\ExecutionStarted('W', null, null), $time)];
    for ($i = 1; $i <= $steps; $i++) {
        $past[] = new H\HistoryEvent(new H\TaskScheduled($i, 'Step'), $time);
        $past[] = new H\HistoryEvent(new H\Completed($i, 'result'), $time);
    }
    $turn = static function () use ($workflow, $past): void {
        $result = new OrchestrationExecutor('instance', 'execution')->execute($workflow, null, $past);
        count($result->actions) === 1 || throw new LogicException('unexpected turn');
    };
    $rounds = max(5, intdiv(20_000, $steps + 20));
    for ($i = 0; $i < max(2, intdiv($rounds, 5)); $i++) { $turn(); }
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $turn();
    $peak = memory_get_peak_usage() - $before;
    $start = hrtime(true);
    for ($i = 0; $i < $rounds; $i++) { $turn(); }
    $us = (hrtime(true) - $start) / 1000 / $rounds;
    $leak = memory_get_usage() - $before;
    echo json_encode(['us' => $us, 'peakKb' => $peak / 1024, 'leakKb' => $leak / 1024, 'rounds' => $rounds]);
    exit;
}

$samples = (int) ($argv[1] ?? 15);
$main = $argv[2] ?? null;
$here = dirname(__DIR__);
$variants = [...($main === null ? [] : ['main yield' => [$main, 'yield']]), 'yield' => [$here, 'yield'], 'yield from' => [$here, 'typed'], 'fiber' => [$here, 'fiber']];
$found = [];
foreach ([0, 10, 100, 1000, 5000] as $steps) {
    for ($sample = 0; $sample < $samples; $sample++) {
        foreach ($variants as $name => [$root, $style]) {
            $found[$steps][$name][] = json_decode((string) shell_exec(sprintf('php %s one %s %s %d', escapeshellarg(__FILE__), escapeshellarg($root), $style, $steps)), true, flags: JSON_THROW_ON_ERROR);
        }
    }
}
echo "| Finished activities | Style | Turn, median (min to max) | Peak memory | Left after all turns | Turns timed |\n| ---: | --- | ---: | ---: | ---: | ---: |\n";
foreach ($found as $steps => $byName) {
    foreach ($byName as $name => $all) {
        $us = array_column($all, 'us');
        sort($us);
        printf("| %d | %s | %.0f µs (%.0f to %.0f) | %.0f KB | %.0f KB | %d × %d |\n", $steps, $name, $us[intdiv(count($us), 2)], $us[0], end($us),
            max(array_column($all, 'peakKb')), max(array_column($all, 'leakKb')), count($all), $all[0]['rounds']);
    }
}
