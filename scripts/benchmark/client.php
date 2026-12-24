<?php

// php client.php [project root]: time and CPU time of client calls to a local HTTP server
declare(strict_types=1);

use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\State\StateItem;

require ($argv[1] ?? dirname(__DIR__, 2)) . '/vendor/autoload.php';

/** Microseconds of CPU time that this process has used. */
function cpu(): float
{
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e6 + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

/** Prints the medians of 9 rounds. */
function bench(string $name, int $times, Closure $work): void
{
    for ($i = 0; $i < 20; ++$i) {
        $work();
    }
    $wall = $cpu = [];
    for ($round = 0; $round < 9; ++$round) {
        [$startedCpu, $started] = [cpu(), hrtime(true)];
        for ($i = 0; $i < $times; ++$i) {
            $work();
        }
        $wall[] = (hrtime(true) - $started) / 1e3 / $times;
        $cpu[] = (cpu() - $startedCpu) / $times;
    }
    sort($wall);
    sort($cpu);
    printf("%-50s %9.0f us %9.0f us CPU\n", $name, $wall[4], $cpu[4]);
}

function server(float $delayMs): int
{
    static $servers = [];
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $process = proc_open([PHP_BINARY, __DIR__ . '/server.php', (string) $port, (string) $delayMs], [], $pipes);
    $servers[] = $process;
    register_shutdown_function(static fn() => proc_terminate($process));
    for ($i = 0; $i < 200 && !($up = @fsockopen('127.0.0.1', $port)); ++$i) {
        usleep(10_000);
    }

    return $port;
}

$client = static function (int $port, int $retries = 0): DaprClient {
    putenv("DAPR_HTTP_ENDPOINT=http://127.0.0.1:{$port}");

    return DaprClient::create(retries: $retries);
};
$fast = server(0);
$slow = server(5);

$curl = curl_init();
curl_setopt_array($curl, [CURLOPT_URL => "http://127.0.0.1:{$fast}/v1.0/state/s/k", CURLOPT_RETURNTRANSFER => true]);
bench('plain cURL: one GET', 300, static fn() => curl_exec($curl));

$dapr = $client($fast);
$get = static fn() => $dapr->state->get('s', 'k');
$dapr->state->get('s', 'k');
bench('state->get()', 200, $get);
bench('state->save()', 200, static fn() => $dapr->state->save('s', new StateItem('k', ['a' => 1])));
bench('pubsub->publish()', 200, static fn() => $dapr->pubsub->publish('p', 't', ['a' => 1]));
bench('invoke->invoke()', 200, static fn() => $dapr->invoke->invoke('app', 'method', ['a' => 1]));
$retrying = $client($fast, 3);
bench('state->get() with retries: 3', 200, static fn() => $retrying->state->get('s', 'k'));
bench('state->get() inside all()', 200, static fn() => Concurrent::all($get));
bench('8 x state->get() in all()', 40, static fn() => Concurrent::all(...array_fill(0, 8, $get)));
bench('all() of 10 empty tasks', 500, static fn() => Concurrent::all(...array_fill(0, 10, static fn() => 1)));

$late = $client($slow);
$wait = static fn() => $late->state->get('s', 'k');
bench('5 ms answer: state->get()', 20, $wait);
bench('5 ms answer: 8 x state->get() in all()', 20, static fn() => Concurrent::all(...array_fill(0, 8, $wait)));
bench('all() of one delay(0.005)', 20, static fn() => Concurrent::all(static fn() => Concurrent::delay(0.005)));

$before = memory_get_usage();
memory_reset_peak_usage();
Concurrent::all(...array_fill(0, 100, $wait));
printf("%-50s %9.0f KB\n", 'peak memory per call, 100 x state->get() in all()', (memory_get_peak_usage() - $before) / 102_400);
