<?php

declare(strict_types=1);

/*
 * Check 5: calls to Dapr and time per call to an actor with ten properties.
 *
 *   DAPR_DIR=... REDIS_SERVER=... [PORTS=24000] php experiment/bench.php worker|web [runs] [delay to Redis per direction in ms] [items]
 *
 * `worker` is one long-running process, `web` starts PHP anew for each call. The versions take turns, so that other load on
 * the machine meets all. The time is the one inside the app: from the callback until its answer.
 */

require_once __DIR__ . '/Stack.php';

$host = $argv[1] ?? 'worker';
$runs = (int) ($argv[2] ?? 200);
$delay = (float) ($argv[3] ?? 0);
$items = (int) ($argv[4] ?? 10); // in one of the ten properties
$stack = new Stack(isWeb: $host === 'web', storeDelay: $delay);
$types = ['Today', 'Plain', 'Tracking'];
foreach ($types as $type) {
    $stack->call($type, 'bench', 'fill', $items);
}
$methods = ['nothing' => null, 'readOne' => null, 'readAll' => null, 'changeOne' => null, 'changeAll' => 1];
$skip = count($stack->lines('times.log'));
for ($run = 0; $run < $runs; ++$run) {
    foreach ($methods as $method => $argument) {
        foreach ([...array_slice($types, $run % 3), ...array_slice($types, 0, $run % 3)] as $type) {
            [$status] = $stack->call($type, 'bench', $method, $argument);
            $status === 200 || exit("{$type}.{$method} failed with {$status}\n");
        }
        if ($method === 'changeAll' && $run % 10 === 9) {
            foreach ($types as $type) {
                $stack->call($type, 'bench', 'fill', $items); // changeAll makes the state grow
            }
        }
    }
}
$times = [];
foreach (array_slice($stack->lines('times.log'), $skip) as $line) {
    [$type, $method, $ms, $reads, $writes] = json_decode($line);
    $times[$method][$type][] = [$ms, "{$reads}+{$writes}"];
}
echo "{$host}, {$runs} runs, Redis " . ($delay > 0 ? 2 * $delay . ' ms away' : 'on this machine') . ", {$items} items\n";
echo "| call | today: reads+writes | ms, median (p10 to p90) | plain: reads+writes | ms, median (p10 to p90) | alternative: reads+writes | ms, median (p10 to p90) |\n|---|---|---|---|---|---|---|\n";
foreach (array_keys($methods) as $method) {
    echo "| {$method} ";
    foreach ($types as $type) {
        $ms = array_column($times[$method][$type], 0);
        sort($ms);
        $at = static fn(float $share): float => $ms[(int) ($share * (count($ms) - 1))];
        $calls = implode(' or ', array_unique(array_column($times[$method][$type], 1)));
        printf('| %s | %.1f (%.1f to %.1f) ', $calls, $at(0.5), $at(0.1), $at(0.9));
    }
    echo "|\n";
}
