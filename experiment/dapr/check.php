<?php
// Runs the scenarios of check 6 against a sidecar and starts and kills the workers itself.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dapr\Client\DaprClient;

$log = $argv[1];
$client = DaprClient::create(timeout: 30.0);
$client->sidecar->awaitStarted(maxAttempts: 60);
$start = static function (string $style) use ($log) {
    $process = proc_open(['php', __DIR__ . '/worker.php', $style], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
    return $process;
};
$kill = static function ($process): void { proc_terminate($process, 9); proc_close($process); };
$expected = ['r-42', 'parcel of r-42', 'mailed parcel of r-42', 'invoice over 42'];

/** Kills when the log says so; every scenario: style before, text to wait for, extra seconds, style after */
$scenarios = [
    'yield, not killed' => ['yield', null, 0, null],
    'fiber, not killed' => ['fiber', null, 0, null],
    'fiber, killed during an activity' => ['fiber', 'activity Charge starts', 1, 'fiber'],
    'fiber, killed during the timer' => ['fiber', 'activity Charge ends', 2, 'fiber'],
    'fiber, killed during the child workflow' => ['fiber', 'activity Pack starts', 1, 'fiber'],
    'started with yield, killed during the timer, finished on a fiber' => ['yield', 'activity Charge ends', 2, 'fiber'],
];
$failed = false;
$shapes = [];
foreach ($scenarios as $title => [$style, $until, $extra, $after]) {
    file_put_contents($log, "=== $title\n", FILE_APPEND);
    $offset = filesize($log);
    $worker = $start($style);
    $id = $client->workflow->schedule('Order', ['id' => 'o1', 'amount' => 42]);
    $client->workflow->waitForStart($id);
    if ($until !== null) {
        for ($try = 0; !str_contains((string) file_get_contents($log, offset: $offset), $until); $try++) { $try < 300 || throw new RuntimeException("never: $until"); usleep(100_000); }
        sleep($extra);
        $kill($worker);
        file_put_contents($log, "--- worker killed with SIGKILL\n", FILE_APPEND);
        sleep(2);
        $worker = $start($after);
    }
    $state = $client->workflow->waitForCompletion($id, timeoutSeconds: 90);
    $history = $client->workflow->getHistory($id);
    $kill($worker);
    $shape = array_values(array_filter(array_map(static fn($e): string => trim("$e->type $e->name"), $history), static fn(string $line): bool => !str_starts_with($line, 'workflowStarted') && !str_starts_with($line, 'orchestratorStarted')));
    sort($shape); // events of parallel activities may arrive in any order
    $shapes[$title] = $shape;
    $ok = $state->getOutput('array') === $expected && $shape === $shapes['yield, not killed'];
    $failed = $failed || !$ok;
    printf("%s  %s: %s, %s, history of %d events, %d without turn starts%s\n", $ok ? 'OK  ' : 'FAIL', $title, $state->runtimeStatus->value, json_encode($state->getOutput('array')), count($history), count($shape),
        $shape === $shapes['yield, not killed'] ? ' (same as with yield)' : ' DIFFERS: ' . json_encode($shape));
}
exit($failed ? 1 : 0);
