<?php

// php cold.php [project root]: what a PHP-FPM worker does for each request, with a warm opcache as in production
declare(strict_types=1);

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Psr7\ServerRequest;

const SCENARIOS = ['client', 'call', 'event'];

if (PHP_SAPI === 'cli') {
    // PHP's own web server starts every request with nothing loaded and keeps the opcache, like PHP-FPM.
    $start = static function (string $code, int $port, array $flags = []): void {
        $process = proc_open([PHP_BINARY, ...$flags, ...explode(' ', $code)], [2 => ['file', '/dev/null', 'w']], $pipes);
        register_shutdown_function(static fn() => proc_terminate($process));
        for ($i = 0; $i < 200 && !@fsockopen('127.0.0.1', $port); ++$i) {
            usleep(10_000);
        }
    };
    [$web, $sidecar] = [random_int(20_000, 25_999), random_int(26_000, 31_999)];
    putenv("DAPR_HTTP_ENDPOINT=http://127.0.0.1:{$sidecar}");
    putenv('SDK_ROOT=' . realpath($argv[1] ?? dirname(__DIR__, 2)));
    $start(__DIR__ . "/server.php {$sidecar}", $sidecar);
    $start("-S 127.0.0.1:{$web} " . __FILE__, $web, ['-dopcache.enable=1', '-dopcache.enable_cli=1', '-dpcov.enabled=0']);
    foreach (SCENARIOS as $scenario) {
        $runs = [];
        for ($i = 0; $i < 220; ++$i) {
            $run = json_decode((string) file_get_contents("http://127.0.0.1:{$web}/{$scenario}"), true);
            if ($i >= 20) {
                $runs[] = $run;
            }
        }
        $median = static function (string $what) use ($runs): float {
            $values = array_column($runs, $what);
            sort($values);

            return $values[intdiv(count($values), 2)];
        };
        printf(
            "%-10s %7.0f us %7.0f us CPU %5d files %7.0f KB\n",
            $scenario,
            $median('us'),
            $median('cpu'),
            $median('files'),
            $median('kb'),
        );
    }

    return;
}

$cpu = static function (): float {
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e6 + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
};
[$startedCpu, $started] = [$cpu(), hrtime(true)];
require getenv('SDK_ROOT') . '/vendor/autoload.php';
switch (trim($_SERVER['REQUEST_URI'], '/')) {
    case 'client':
        DaprClient::create();
        break;
    case 'call':
        DaprClient::create()->state->get('s', 'k');
        break;
    case 'event':
        $app = new DaprAppBuilder()->topic(new Subscription('pubsub', 'orders'), static function (): void {})->build();
        $event = '{"id":"1","source":"s","type":"t","specversion":"1.0","datacontenttype":"application/json","data":{"a":1}}';
        $status = $app->handle(new ServerRequest('POST', '/dapr/pubsub/pubsub/orders', [], $event))->getStatusCode();
        $status === 200 || throw new LogicException("The event got status {$status}");
        break;
}
echo json_encode([
    'us' => (hrtime(true) - $started) / 1e3,
    'cpu' => $cpu() - $startedCpu,
    'files' => count(get_included_files()) - 1,
    'kb' => memory_get_peak_usage() / 1024,
]);
