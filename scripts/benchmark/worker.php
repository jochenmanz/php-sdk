<?php

// php worker.php [project root]: how fast a topic worker takes events from a gRPC stream, hands them to the app and confirms them
declare(strict_types=1);

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\SidecarConfig;
use Dapr\Grpc\Internal\Codec;
use Dapr\PubSub\Subscription;
use Dapr\PubSub\TopicWorker;
use Dapr\Tests\Mocks\GrpcServer;
use Psr\Log\NullLogger;

require ($argv[1] ?? dirname(__DIR__, 2)) . '/vendor/autoload.php';

if (($argv[2] ?? '') === 'sidecar') {
    // A process of its own: sends all events at once and ends when they are confirmed.
    require_once dirname(__DIR__, 2) . '/tests/Mocks/GrpcServer.php';
    $listener = stream_socket_server("tcp://127.0.0.1:{$argv[3]}");
    $connection = stream_socket_accept($listener, 10);
    $confirmed = 0;
    $codec = new Codec();
    $server = new GrpcServer(static function (GrpcServer $server, int $stream, string $path, string $bytes) use (
        &$confirmed,
        $argv,
        $codec,
    ): void {
        if (array_key_exists('event_processed', $codec->decode('SubscribeTopicEventsRequestAlpha1', $bytes))) {
            ++$confirmed;

            return;
        }
        $event = $codec->encode('SubscribeTopicEventsResponseAlpha1', ['event_message' => [
            'id' => '1',
            'source' => 'shop',
            'type' => 'order.placed',
            'spec_version' => '1.0',
            'data_content_type' => 'application/json',
            'data' => '{"id":7,"lines":["a","b"]}',
            'topic' => 'orders',
            'pubsub_name' => 'pubsub',
            'path' => '/',
        ]]);
        $server->respond($stream, ...array_fill(0, (int) $argv[4], $event));
    }, accepted: $connection);
    while ($confirmed < (int) $argv[4]) {
        [$read, $write, $except] = [[$connection], null, null];
        stream_select($read, $write, $except, 1);
        $server->tick();
    }

    return;
}

function freePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');

    return (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
}

function cpu(): float
{
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e6 + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

$http = freePort();
$answers = proc_open([PHP_BINARY, __DIR__ . '/server.php', (string) $http, '2'], [], $pipes);
register_shutdown_function(static fn() => proc_terminate($answers));
putenv("DAPR_HTTP_ENDPOINT=http://127.0.0.1:{$http}");
$client = DaprClient::create();

$scenarios = [
    'a handler that does nothing' => [2000, 10, static function (): void {}],
    'a handler that reads a state in 2 ms' => [300, 10, static function () use ($client): void {
        $client->state->get('s', 'k');
    }],
];
foreach ($scenarios as $name => [$events, $concurrency, $handler]) {
    $wall = $cpu = [];
    for ($round = 0; $round < 5; ++$round) {
        $port = freePort();
        $sidecar = proc_open(
            [PHP_BINARY, __FILE__, realpath($argv[1] ?? dirname(__DIR__, 2)), 'sidecar', (string) $port, (string) $events],
            [],
            $pipes,
        );
        usleep(300_000);
        $app = new DaprAppBuilder()->topic(new Subscription('pubsub', 'orders'), $handler)->build();
        $worker = null;
        $handled = 0;
        $counting = new class($app, $handled, $events, $worker) implements Psr\Http\Server\RequestHandlerInterface {
            public function __construct(private $app, private int &$handled, private int $events, private &$worker) {}

            public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface
            {
                $response = $this->app->handle($request);
                if ($request->getMethod() === 'POST' && ++$this->handled === $this->events) {
                    $this->worker->stop();
                }

                return $response;
            }
        };
        $worker = TopicWorker::inProcess($counting, $concurrency, new SidecarConfig(
            grpcEndpoint: "127.0.0.1:{$port}",
        ), new NullLogger());
        [$startedCpu, $started] = [cpu(), hrtime(true)];
        $worker->run();
        $wall[] = (hrtime(true) - $started) / 1e3 / $events;
        $cpu[] = (cpu() - $startedCpu) / $events;
        proc_close($sidecar);
    }
    sort($wall);
    sort($cpu);
    printf("%-42s %7.0f us %7.0f us CPU per event\n", $name, $wall[2], $cpu[2]);
}
