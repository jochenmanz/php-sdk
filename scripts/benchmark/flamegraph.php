<?php

// php flamegraph.php [--wall] [scenario | script.php [arguments]]: shows which functions use the time, see readme.md
declare(strict_types=1);

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\PubSub\Subscription;
use Dapr\State\StateItem;
use GuzzleHttp\Psr7\ServerRequest;

const SECONDS = 5;

$arguments = array_slice($argv, 1);
$wall = ($arguments[0] ?? '') === '--wall';
$arguments = array_slice($arguments, $wall ? 1 : 0);
$scenario = $arguments[0] ?? 'get';
$output = getenv('FLAMEGRAPH_OUTPUT');
if ($output === false) {
    // Again in a process like in production: with the opcache, and without extensions that slow PHP down.
    $output = sys_get_temp_dir() . '/dapr-flamegraph-' . basename($scenario, '.php') . '.html';
    $php = [PHP_BINARY, '-dopcache.enable_cli=1', '-dpcov.enabled=0', '-dxdebug.mode=off', '-dzend.assertions=-1'];
    extension_loaded('excimer') || ($php[] = '-dextension=' . (getenv('EXCIMER') ?: 'excimer'));
    $process = proc_open([...$php, ...$argv], [], $pipes, null, ['FLAMEGRAPH_OUTPUT' => $output] + getenv());
    exit(proc_close($process));
}
putenv('FLAMEGRAPH_OUTPUT'); // or a profiled script could not start this one
if (!extension_loaded('excimer')) {
    fwrite(STDERR, "This needs the extension excimer: `pie install wikimedia/excimer` or `pecl install excimer`.\n");
    exit(1);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** Starts the local stand-in for the sidecar and returns a client for it. */
$client = static function (): DaprClient {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $process = proc_open([PHP_BINARY, __DIR__ . '/server.php', (string) $port], [], $pipes);
    register_shutdown_function(static fn() => proc_terminate($process));
    for ($i = 0; $i < 200 && !@fsockopen('127.0.0.1', $port); ++$i) {
        usleep(10_000);
    }
    putenv("DAPR_HTTP_ENDPOINT=http://127.0.0.1:{$port}");

    return DaprClient::create();
};
$scenarios = [
    'get' => static function () use ($client): Closure {
        $dapr = $client();

        return static fn() => $dapr->state->get('store', 'key');
    },
    'save' => static function () use ($client): Closure {
        $dapr = $client();

        return static fn() => $dapr->state->save('store', new StateItem('key', ['a' => 1]));
    },
    'publish' => static function () use ($client): Closure {
        $dapr = $client();

        return static fn() => $dapr->pubsub->publish('pubsub', 'orders', ['a' => 1]);
    },
    'concurrent' => static function () use ($client): Closure {
        $dapr = $client();
        $get = static fn() => $dapr->state->get('store', 'key');

        return static fn() => Concurrent::all(...array_fill(0, 8, $get));
    },
    'event' => static function (): Closure {
        $app = new DaprAppBuilder()->topic(new Subscription('pubsub', 'orders'), static function (): void {})->build();
        $event = '{"id":"1","source":"s","type":"t","specversion":"1.0","datacontenttype":"application/json","data":{"a":1}}';

        return static fn() => $app->handle(new ServerRequest('POST', '/dapr/pubsub/pubsub/orders', [], $event));
    },
];
if (!array_key_exists($scenario, $scenarios) && !is_file($scenario)) {
    fwrite(STDERR, "'{$scenario}' is no file and none of the scenarios " . implode(', ', array_keys($scenarios)) . "\n");
    exit(1);
}

$profiler = new ExcimerProfiler();
$profiler->setEventType($wall ? EXCIMER_REAL : EXCIMER_CPU);
$profiler->setPeriod(0.001);
$calls = 0;
// Also when the script ends with exit() or an exception
$report = static function () use ($profiler, $scenario, $wall, $output, &$calls): void {
    $profiler->stop();
    $log = $profiler->getLog();
    $samples = $log->getEventCount();
    if ($samples === 0) {
        fwrite(STDERR, "The script was too short to measure.\n");
        exit(1);
    }

    $root = dirname(__DIR__, 2) . '/';
    $stacks = str_replace($root, '', $log->formatCollapsed());
    $text = substr($output, 0, -4) . 'txt';

    /** Every function as [name, samples, functions that it called]. */
    $tree = static function (array $stacks) use (&$tree): array {
        $functions = [];
        foreach ($stacks as [$names, $count]) {
            $name = array_shift($names);
            $functions[$name][0] = ($functions[$name][0] ?? 0) + $count;
            if ($names !== []) {
                $functions[$name][1][] = [$names, $count];
            }
        }
        ksort($functions);

        return array_map(
            static fn(string|int $name, array $of): array => [(string) $name, $of[0], $tree($of[1] ?? [])],
            array_keys($functions),
            $functions,
        );
    };
    $parsed = array_map(static function (string $line): array {
        $space = strrpos($line, ' ');

        return [explode(';', substr($line, 0, $space)), (int) substr($line, $space + 1)];
    }, explode("\n", trim($stacks)));
    $kind = $wall ? 'elapsed time' : 'CPU time';
    $page = strtr(file_get_contents(__DIR__ . '/flamegraph.html'), [
        '{{title}}' => htmlspecialchars("{$scenario}, {$kind}"),
        '{{tree}}' => json_encode(['all', $samples, $tree($parsed)], JSON_THROW_ON_ERROR | JSON_HEX_TAG, 4096),
    ]);
    if (file_put_contents($text, $stacks) === false || file_put_contents($output, $page) === false) {
        exit(1);
    }

    echo "\n{$scenario}, {$kind}, {$samples} samples", $calls === 0 ? '' : " of {$calls} calls", "\n\n  self   total  function\n";
    $functions = $log->aggregateByFunction();
    uasort($functions, static fn(array $a, array $b): int => $b['self'] <=> $a['self']);
    foreach (array_slice($functions, 0, 15) as $name => $of) {
        printf("%5.1f%%  %5.1f%%  %s\n", 100 * $of['self'] / $samples, 100 * $of['inclusive'] / $samples, str_replace($root, '', $name));
    }
    echo "\nFlamegraph: {$output}\nStacks:     {$text}\n";
};
if (array_key_exists($scenario, $scenarios)) {
    $call = $scenarios[$scenario]();
    for ($i = 0; $i < 200; ++$i) {
        $call(); // loads the classes, which happens only once
    }
    register_shutdown_function($report);
    $end = hrtime(true) + (SECONDS * 1_000_000_000);
    $profiler->start();
    for (; hrtime(true) < $end; ++$calls) {
        $call();
    }

    return;
}
register_shutdown_function($report);
$profiler->start();
(static function (array $argv): void {
    $_SERVER['argv'] = $argv;
    $_SERVER['argc'] = $argc = count($argv);
    require $argv[0];
})($arguments);
