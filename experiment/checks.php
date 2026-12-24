<?php

declare(strict_types=1);

/*
 * Check 6: checks 1 to 4 on a real Dapr, and the sidecar killed during the save. See Stack for the variables it needs.
 *
 *   DAPR_DIR=... REDIS_SERVER=... [PORTS=24000] php experiment/checks.php [number of random kills] [keep]
 */

require_once __DIR__ . '/Stack.php';

$kills = (int) ($argv[1] ?? 20);
$failed = 0;
$check = static function (string $what, mixed $expected, mixed $actual) use (&$failed): void {
    $isOk = $expected == $actual;
    $failed += $isOk ? 0 : 1;
    echo $isOk ? '  ok    ' : '  FAIL  ', $what, "\n";
    if (!$isOk) {
        echo '        expected ', json_encode($expected), "\n        got      ", json_encode($actual), "\n";
    }
};
$saves = static fn(Stack $stack): int => count(array_filter(
    $stack->lines('times.log'),
    static fn(string $line): bool => json_decode($line)[4] > 0,
));

/** Starts `changeTwo()` and returns when it is about to save; `$go()` lets it. */
$atTheSave = static function (Stack $stack, string $id, int $value, ?CurlHandle $other = null): array {
    $signal = $stack->directory . '/signal';
    array_map(static fn(string $file): bool => !file_exists($file) || unlink($file), ["{$signal}.ready", "{$signal}.go", "{$signal}.saving"]);
    $multi = curl_multi_init();
    $request = $stack->request('Plain', $id, 'changeTwo', $value);
    curl_multi_add_handle($multi, $request);
    while (!file_exists("{$signal}.ready")) {
        curl_multi_exec($multi, $running);
        usleep(200);
        clearstatcache();
    }
    if ($other !== null) {
        curl_multi_add_handle($multi, $other);
        for ($i = 0; $i < 100; ++$i) { // sends it
            curl_multi_exec($multi, $running);
            usleep(1000);
        }
    }
    $finish = static function () use ($multi, $request): int {
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.01);
        } while ($running > 0);

        return curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    };
    $go = static function () use ($signal): void {
        touch("{$signal}.go");
        while (!file_exists("{$signal}.saving")) {
            clearstatcache();
        }
    };

    return [$go, $finish];
};

$keepActive = ($argv[2] ?? '') === 'keep';
echo $keepActive ? "== actors stay in memory (keepActive)\n" : "== actors are loaded for every call (default)\n";
$stack = new Stack(keepActive: $keepActive);

echo "Check 1\n";
$stack->call('Plain', 'a', 'fill', 2);
$before = $stack->stored('Plain', 'a');
$check('all ten keys are stored', 10, count($before));
$count = $saves($stack);
[, $all] = $stack->call('Plain', 'a', 'readAll');
$check('reading gives dates and decimals back', ['2026-01-01T10:00:00+02:00 123456', 19.99, '19.90'], array_slice($all, 2, 3));
$check('an unchanged object writes nothing', [$count, $before], [$saves($stack), $stack->stored('Plain', 'a')]);
$stack->call('Plain', 'a', 'changeInside');
$stored = $stack->stored('Plain', 'a');
$check('changes inside an array and an object are saved', [3, 'inside', 'Bonn'], [count($stored['items']), $stored['items'][2]['sku'], $stored['address']['city']]);

echo "Check 2\n";
$stack->call('Plain', 'a', 'deleteSome');
$check('unset() deletes the keys', ['count', 'note'], array_values(array_diff(array_keys($before), array_keys($stack->stored('Plain', 'a')))));
$all = $stack->call('Plain', 'a', 'readAll')[1];
$check('and the defaults return', [0, null], [$all[5], $all[7]]);
$stack->call('Today', 'b', 'fill', 2);
$stack->call('Plain', 'b', 'fill', 2);
$check('both versions store the same JSON', $stack->stored('Today', 'b'), $stack->stored('Plain', 'b'));

echo "Check 3\n";
foreach (['Today', 'Plain'] as $type) {
    $stack->call($type, 'c', 'fill', 1);
    [$status, $result] = $stack->call($type, 'c', 'outer', 'work');
    $check("{$type}: the inner call sees the change", [200, ['inner' => ['seen' => 77], 'after' => [77, 'inner', 'inner']]], [$status, $result]);
    $check("{$type}: both changes are saved", [77, 'inner'], [$stack->stored($type, 'c')['count'], $stack->stored($type, 'c')['note']]);
    $stack->call($type, 'd', 'fill', 1);
    $old = $stack->stored($type, 'd');
    [$status, $result] = $stack->call($type, 'd', 'outer', 'fail');
    $check("{$type}: after a failed inner call the last saved values are back", [200, [1, 'note', 'Köln']], [$status, $result['after']]);
    $check("{$type}: and nothing was written", $old, $stack->stored($type, 'd'));
}

echo "Check 4\n";
$stack->call('Plain', 'e', 'fill', 1);
[$go, $finish] = $atTheSave($stack, 'e', 5, $stack->request('Relay', 'e', 'writeIntoCart'));
$stack->signal('redis', SIGSTOP); // so the save hangs until the late write has happened
$go();
usleep(700_000);
$stack->signal('redis', SIGCONT);
$check('the call itself succeeds', 200, $finish());
$check('the late write is in the log', 1, count(preg_grep('/error: Cart of actor Plain\|\|e was changed while it was saved. Not saved: note/', $stack->lines('app.log'))));
$check('memory and store agree', [5, 'note', 5, 'note'], [
    $stack->stored('Plain', 'e')['count'], $stack->stored('Plain', 'e')['note'],
    $stack->call('Plain', 'e', 'readOne')[1], $stack->call('Plain', 'e', 'readAll')[1][7],
]);

echo "Check 6: the sidecar is killed during the save\n";
$stack->call('Plain', 'k', 'fill', 1);
$outcomes = [];
$kill = static function (int $round, callable $during) use ($stack, $atTheSave, &$outcomes, $check): void {
    $old = $stack->stored('Plain', 'k');
    [$go, $finish] = $atTheSave($stack, 'k', 1000 * ($round + 1));
    $during($go);
    $stack->waitFor('daprd');
    $status = $finish();
    usleep(100_000);
    $stored = $stack->stored('Plain', 'k');
    $stack->startSidecar();
    $isNew = $stored['count'] === 1000 * ($round + 1);
    $isWhole = $stored == ($isNew ? ['count' => 1000 * ($round + 1), 'total' => 1000 * ($round + 1)] : []) + $old;
    $read = $stack->call('Plain', 'k', 'readAll')[1];
    $isRead = $read[5] === $stored['count'] && $read[3] == $stored['total'];
    $stack->call('Plain', 'k', 'changeOne');
    $isNext = $stack->stored('Plain', 'k')['count'] === $stored['count'] + 1;
    $outcomes[] = ($status === 200 ? 'confirmed' : 'failed') . ', store ' . ($isNew ? 'new' : 'old');
    if (!$isWhole || !$isRead || !$isNext || $status === 200 && !$isNew) {
        $check("kill {$round}", 'whole, read back, next save works', [$isWhole, $isRead, $isNext, $status, $stored, $read]);
    }
};
// Redis has the transaction in its queue and applies it after the sidecar is gone.
$kill(0, static function (callable $go) use ($stack): void {
    $stack->signal('redis', SIGSTOP);
    $go();
    usleep(300_000);
    $stack->signal('daprd', SIGKILL);
    usleep(100_000);
    $stack->signal('redis', SIGCONT);
});
$check('killed while Redis was stopped: the actor failed, and the next call reads what the store has', true, str_starts_with($outcomes[0], 'failed'));
echo "        outcome: {$outcomes[0]}\n";
$outcomes = [];
for ($round = 1; $round <= $kills; ++$round) {
    $kill($round, static function (callable $go) use ($stack, $round, $kills): void {
        $go();
        $until = hrtime(true) + (int) (3e6 * ($round - 1) / $kills);
        while (hrtime(true) < $until) {
        }
        $stack->signal('daprd', SIGKILL);
    });
}
$check("{$kills} kills from 0 to 3 ms after the call returned", $kills, count($outcomes));
foreach (array_count_values($outcomes) as $outcome => $times) {
    echo "        {$times} x {$outcome}\n";
}
$stack->stop();
echo $failed === 0 ? "All checks hold.\n" : "{$failed} checks failed.\n";
exit($failed === 0 ? 0 : 1);
