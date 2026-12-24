<?php

declare(strict_types=1);

/*
 * Runs a client, an app and a worker with only the runtime dependencies. The app is served by PHP's web server, and its
 * fallback handler plays the sidecar's HTTP API. The sidecar's gRPC API is the mock server of the unit tests.
 *
 *     php smoke.php <project>
 */

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\Client\DaprClient;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\PubSub\Subscription;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require (PHP_SAPI === 'cli-server' ? getenv('SMOKE_PROJECT') : $argv[1]) . '/vendor/autoload.php';

function check(bool $condition, string $what): void
{
    if (!$condition) {
        fwrite(STDERR, "Failed: $what\n");
        exit(1);
    }
}

if (PHP_SAPI === 'cli-server') {
    $sidecar = new class implements RequestHandlerInterface {
        #[\Override]
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return $request->getUri()->getPath() === '/v1.0/state/store/greeting'
                ? new Response(200, ['Content-Type' => 'application/json'], '"hello"')
                : new Response(404);
        }
    };
    $app = new DaprAppBuilder()
        ->topic(
            new Subscription('pubsub', 'orders'),
            static fn(TopicEvent $event): DeliveryStatus => $event->event->data === ['id' => 7]
                ? DeliveryStatus::Success
                : DeliveryStatus::Drop,
        )
        ->fallback($sidecar)
        ->build();
    new SapiEmitter()->emit($app->handle(ServerRequest::fromGlobals()));

    return;
}

require __DIR__ . '/../../tests/Mocks/GrpcServer.php';

// gRPC works without the official packages, see docs/adr/0001-http-only.md.
check(!class_exists('Grpc\BaseStub') && !class_exists('Google\Protobuf\Internal\Message'), 'no gRPC package is installed');

// The client and the app
$probe = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($probe, false);
fclose($probe);
$server = proc_open([PHP_BINARY, '-S', $address, __FILE__], [['file', '/dev/null', 'r'], STDERR, STDERR], $pipes, null, [
    ...getenv(),
    'SMOKE_PROJECT' => $argv[1],
]);
register_shutdown_function(static fn() => proc_terminate($server));
for ($i = 0; $i < 100 && !($up = @stream_socket_client("tcp://$address")); $i++) {
    usleep(50_000);
}
putenv("DAPR_HTTP_ENDPOINT=http://$address");
$state = DaprClient::create()->state;
[$first, $second] = Concurrent::all(
    static fn() => $state->get('store', 'greeting')->value,
    static fn() => $state->get('store', 'greeting')->value,
);
check($first === 'hello' && $second === 'hello', 'the client reads a state');

$http = new CurlTransport(new SidecarConfig("http://$address"));
$subscriptions = json_decode((string) $http->request('GET', '/dapr/subscribe')->wait()->getBody(), true);
check(($subscriptions[0]['topic'] ?? null) === 'orders', 'the app announces its topic');
$delivery = $http->request('POST', '/' . ltrim($subscriptions[0]['route'] ?? $subscriptions[0]['routes']['default'], '/'), [
    'headers' => ['Content-Type' => 'application/cloudevents+json'],
    'body' => json_encode([
        'specversion' => '1.0',
        'id' => '1',
        'source' => 'smoke',
        'type' => 'order',
        'datacontenttype' => 'application/json',
        'data' => ['id' => 7],
    ]),
])->wait();
check(json_decode((string) $delivery->getBody(), true) === ['status' => 'SUCCESS'], 'the app handles an event');

// The worker, over a real connection
$worker = null;
$result = null;
$codec = new Codec();
$listener = stream_socket_server('tcp://127.0.0.1:0');
stream_set_blocking($listener, false);
$sidecar = new class($listener, static function (GrpcServer $server, int $stream, string $path, string $message) use (
    &$worker,
    &$result,
    $codec,
): void {
    if (str_ends_with($path, '/GetWorkItems')) {
        $server->respond($stream, $codec->encode('WorkItem', [
            'activityRequest' => ['name' => 'Double', 'taskId' => 1, 'input' => ['value' => '21']],
            'completionToken' => 'token',
        ]));

        return;
    }
    $server->respond($stream, '');
    $server->end($stream);
    if (str_ends_with($path, '/CompleteActivityTask')) {
        $result = $codec->decode('ActivityResponse', $message)['result']['value'];
        $worker->stop();
    }
}) implements Ticker {
    private ?GrpcServer $connection = null;

    private readonly float $deadline;

    public function __construct(
        private mixed $listener,
        private Closure $onMessage,
    ) {
        $this->deadline = microtime(true) + 20.0;
    }

    #[\Override]
    public function tick(): void
    {
        check(microtime(true) < $this->deadline, 'the worker finishes within 20 seconds');
        if ($this->connection === null && ($socket = @stream_socket_accept($this->listener, 0))) {
            $this->connection = new GrpcServer($this->onMessage, accepted: $socket);
        }
    }

    #[\Override]
    public function inFlight(): int
    {
        return 0;
    }
};
Scheduler::get()->attach($sidecar);
$worker = WorkflowWorker::inProcess(
    new Registry()->activity('Double', static fn(ActivityContext $context, int $number): int => $number * 2),
    sidecar: new SidecarConfig(grpcEndpoint: stream_socket_get_name($listener, false)),
);
$worker->run();
check($result === '42', 'the worker runs an activity');
echo "The client, the app and the worker work\n";
