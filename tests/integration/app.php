<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorState;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\Client\AppId;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Consistency\Consistency;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use Dapr\PubSub\Topic;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateItem;
use Dapr\State\StateManager;
use Dapr\State\TransactionalState;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[\Dapr\Actors\Attributes\ActorInterface]
interface ISimpleActor
{
    public function increment(int $amount = 1): void;

    public function getCount(): int;

    public function setObject(SimpleObject $object): void;

    public function getObject(): SimpleObject;

    public function aFunction(): bool;

    public function recordTimer(?array $data = null): void;
}

class SimpleObject
{
    public string $foo = '';
    /** @var array */
    public array $bar = [];

    public static function fromArray(array $data): self
    {
        $object = new self();
        $object->foo = $data['foo'] ?? '';
        $object->bar = $data['bar'] ?? [];
        return $object;
    }
}

class SimpleActorState extends ActorState
{
    public int $count = 0;
    public ?SimpleObject $complex_object = null;
}

class SimpleActor extends AbstractActor implements ISimpleActor
{
    public function __construct(
        protected string $id,
        private readonly SimpleActorState $state,
    ) {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'SimpleActor';
    }

    public function remind(string $name, Reminder $data): void
    {
        record('reminder', ['actorId' => $this->id, 'name' => $name, 'data' => $data->data]);
    }

    /**
     * The method the sidecar calls when a timer fires, with the timer's `data`.
     */
    public function recordTimer(?array $data = null): void
    {
        record('timer', ['actorId' => $this->id, 'data' => $data]);
    }

    public function increment(int $amount = 1): void
    {
        $this->state->count += $amount;
    }

    public function getCount(): int
    {
        return $this->state->count ?? 0;
    }

    public function setObject(SimpleObject $object): void
    {
        $this->state->complex_object = $object;
    }

    public function getObject(): SimpleObject
    {
        return $this->state->complex_object;
    }

    public function aFunction(): bool
    {
        return true;
    }
}

#[StateStore('statestore', Consistency::StrongLastWrite->value)]
class TState extends TransactionalState
{
    public string $with_initial = 'initial';
    public ?string $without_initial = null;
    public ?object $complex = null;
}

function assert_test(string $name, bool $passed, string $message = ''): array
{
    return ['name' => $name, 'passed' => $passed, 'message' => $message];
}

function report(array $tests): array
{
    return ['passed' => !in_array(false, array_column($tests, 'passed'), true), 'tests' => $tests];
}

/**
 * Remembers what a callback received, so a test can assert on the real payload. Every callback arrives in some
 * PHP-FPM worker and the test route that waits for it runs in another, so the record lives in a file.
 */
function record(string $source, array $entry): void
{
    file_put_contents(record_path($source), record_line($entry), FILE_APPEND | LOCK_EX);
}

/**
 * Like {@see record()}, for a callback that fires continuously (the cron binding): only its latest entry is kept.
 */
function record_latest(string $source, array $entry): void
{
    file_put_contents(record_path($source), record_line($entry), LOCK_EX);
}

function record_line(array $entry): string
{
    return json_encode(['at' => microtime(true), ...$entry], JSON_THROW_ON_ERROR) . "\n";
}

function record_path(string $source): string
{
    return sys_get_temp_dir() . "/dapr-integration-{$source}.jsonl";
}

/**
 * Polls until a recorded callback of this source satisfies `$matches`; null when none does within the timeout.
 *
 * @param callable(array): bool $matches
 */
function await_record(string $source, callable $matches, float $timeoutSeconds = 15.0): ?array
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        $lines = is_file(record_path($source)) ? file(record_path($source), FILE_IGNORE_NEW_LINES) : false;
        foreach ($lines ?: [] as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && $matches($entry)) {
                return $entry;
            }
        }
        usleep(250_000);
    } while (microtime(true) < $deadline);

    return null;
}

/**
 * @return Closure(TopicEvent): void a topic handler that records every event it receives under `$source`
 */
function topic_recorder(string $source): Closure
{
    return static function (TopicEvent $event) use ($source): void {
        record($source, [
            'topic' => $event->topic,
            'entryId' => $event->entryId,
            'eventId' => $event->event->id,
            'contentType' => $event->event->data_content_type,
            'data' => $event->event->data,
        ]);
    };
}

$logger = new Logger('APP', [new ErrorLogHandler(level: Level::Warning)]);
$http = DaprHttpClient::fromEnvironment();
$transport = new \Dapr\Client\Transport\GuzzleTransport($http);
$tokenContext = new ReentrancyTokenContext();
$actorProxy = new ActorProxy(new ActorHandler($transport, $tokenContext), $logger);
$stateHandler = new StateHandler($transport);
$stateManager = new StateManager($stateHandler);
$pubSubHandler = new PubSubHandler($transport);
$invokeHandler = new InvokeHandler($transport);
$jobsHandler = new JobsHandler($transport);
$configurationHandler = new ConfigurationHandler($transport);

$bulk = new BulkSubscribe(true, 10, 500);

$routes = [
    // Bounded, so a stalled sidecar answers "not healthy" instead of holding a PHP-FPM worker.
    'GET /test/sidecar' => static function () use ($http): array {
        try {
            $status = $http->get('/v1.0/healthz', ['timeout' => 2.0, 'connect_timeout' => 1.0])->getStatusCode();
        } catch (\Throwable) {
            return ['healthy' => false];
        }

        return ['healthy' => $status === 204];
    },
    'GET /test/actors' => static function () use ($actorProxy): array {
        $tests = [];

        /** @var ISimpleActor $proxy */
        $proxy = $actorProxy->get(ISimpleActor::class, 'test-actor-' . uniqid('', true), 'SimpleActor');

        $proxy->increment(1);
        $proxy->increment(2);
        $count = $proxy->getCount();
        $tests[] = assert_test('increment', $count === 3, "Expected 3, got {$count}");

        $obj = new SimpleObject();
        $obj->foo = 'bar';
        $obj->bar = ['baz'];
        $proxy->setObject($obj);
        $getObject = $proxy->getObject();
        $tests[] = assert_test('setObject/getObject', $getObject->foo === 'bar', 'Object not set correctly');

        $aResult = $proxy->aFunction();
        $tests[] = assert_test('aFunction', $aResult === true, 'aFunction returned false');

        return report($tests);
    },
    'GET /test/actors/callbacks' => static function () use ($actorProxy): array {
        $tests = [];
        $marker = uniqid('', true);

        /** @var ISimpleActor $proxy */
        $proxy = $actorProxy->get(ISimpleActor::class, 'test-actor-' . $marker, 'SimpleActor');
        $proxy->increment();

        // A reminder without a period fires once. A timer repeats, so it is deleted once it has been seen.
        $created = $proxy->createReminder(new Reminder(
            'test-reminder',
            new DateInterval('PT1S'),
            ['marker' => $marker],
        ));
        $tests[] = assert_test('createReminder', $created === true, 'Failed to create reminder');
        $created = $proxy->createTimer(new Timer(
            'test-timer',
            new DateInterval('PT1S'),
            new DateInterval('PT1S'),
            'recordTimer',
            ['marker' => $marker],
        ));
        $tests[] = assert_test('createTimer', $created === true, 'Failed to create timer');

        // One deadline for both callbacks, which are due within a second of each other.
        $deadline = microtime(true) + 20.0;
        $reminder = await_record(
            'reminder',
            static fn(array $entry): bool => ($entry['data']['marker'] ?? null) === $marker,
            max(0.5, $deadline - microtime(true)),
        );
        $tests[] = assert_test(
            'reminder_fired',
            $reminder !== null && $reminder['name'] === 'test-reminder' && $reminder['actorId'] === 'test-actor-' . $marker,
            'The reminder callback did not reach the actor with its name and data',
        );

        $timer = await_record(
            'timer',
            static fn(array $entry): bool => ($entry['data']['marker'] ?? null) === $marker,
            max(0.5, $deadline - microtime(true)),
        );
        $tests[] = assert_test(
            'timer_fired',
            $timer !== null && $timer['actorId'] === 'test-actor-' . $marker,
            'The timer callback did not reach the actor with its data',
        );
        $proxy->deleteTimer('test-timer');

        return report($tests);
    },
    'GET /test/state' => static function () use ($stateManager): array {
        $tests = [];
        $key = 'test-key-' . uniqid('', true);

        $stateManager->save('statestore', new StateItem($key, 'hello'));
        $item = $stateManager->get('statestore', $key);
        $tests[] = assert_test('save/get', $item->value === 'hello', "Expected 'hello', got '{$item->value}'");

        $stateManager->deleteKeys('statestore', [$key]);
        $item = $stateManager->get('statestore', $key);
        $tests[] = assert_test('delete', $item->value === null, 'State not deleted');

        return report($tests);
    },
    'GET /test/state/concurrency' => static function () use ($stateHandler): array {
        $tests = [];
        $key = 'concurrency-test-' . uniqid('', true);

        $stateHandler->save('statestore', new StateItem($key, 'initial'));
        $etag = $stateHandler->get('statestore', $key)->etag;
        $tests[] = assert_test('etag', $etag !== null, 'Expected an ETag for the saved key');
        if ($etag === null) {
            return report($tests);
        }

        $stateHandler->save('statestore', new StateItem($key, 'first', Consistency::StrongFirstWrite, $etag));
        $item = $stateHandler->get('statestore', $key)->value;
        $tests[] = assert_test('firstWrite', $item === 'first', "Expected 'first', got '{$item}'");

        // Redis marks the first-write key as ETag-protected. Use a separate key for unconditional overwrites.
        $lastWriteKey = $key . '-last-write';
        $stateHandler->save('statestore', new StateItem($lastWriteKey, 'initial'));
        $stateHandler->save('statestore', new StateItem($lastWriteKey, 'last', Consistency::StrongLastWrite));
        $item = $stateHandler->get('statestore', $lastWriteKey)->value;
        $tests[] = assert_test('lastWrite', $item === 'last', "Expected 'last', got '{$item}'");

        return report($tests);
    },
    'GET /test/state/transactions' => static function () use ($stateManager, $logger): array {
        $tests = [];

        $state = new class($stateManager, $logger) extends TState {};

        $state->begin();
        $state->with_initial = 'modified';
        $state->without_initial = 'new_value';
        $state->commit();

        $state2 = new class($stateManager, $logger) extends TState {};
        $state2->begin();
        $tests[] = assert_test(
            'transaction_upsert',
            $state2->with_initial === 'modified',
            "Expected 'modified', got '{$state2->with_initial}'",
        );
        $tests[] = assert_test(
            'transaction_new_field',
            $state2->without_initial === 'new_value',
            "Expected 'new_value', got '{$state2->without_initial}'",
        );

        return report($tests);
    },
    'GET /test/pubsub' => static function () use ($pubSubHandler, $logger): array {
        $tests = [];
        $testId = uniqid('', true);

        try {
            new Topic('pubsub', 'test_topic', $pubSubHandler, $logger)->publish([
                'message' => 'hello',
                'test_id' => $testId,
            ]);
            $published = true;
        } catch (\Dapr\Exceptions\DaprException) {
            $published = false;
        }
        $tests[] = assert_test('publish', $published, 'Failed to publish event');

        $received = await_record(
            'topic',
            static fn(array $entry): bool => ($entry['data']['test_id'] ?? null) === $testId,
        );
        $tests[] = assert_test(
            'receive',
            $received !== null && $received['entryId'] === null && $received['data']['message'] === 'hello',
            'Subscriber did not receive the event as a single delivery',
        );

        return report($tests);
    },
    'GET /test/pubsub/bulk' => static function () use ($pubSubHandler, $logger): array {
        $tests = [];
        $testId = uniqid('', true);

        $topic = new Topic('pubsub', 'test_bulk_topic', $pubSubHandler, $logger);
        foreach ([1, 2, 3] as $number) {
            $topic->publish(['message' => "bulk-{$number}", 'test_id' => $testId]);
        }

        // One deadline for all three entries, so a missing delivery costs 15 seconds, not 45.
        $deadline = microtime(true) + 15.0;
        foreach ([1, 2, 3] as $number) {
            $received = await_record(
                'bulk',
                static fn(array $entry): bool => ($entry['data']['test_id'] ?? null) === $testId
                    && $entry['data']['message'] === "bulk-{$number}",
                max(0.5, $deadline - microtime(true)),
            );
            $tests[] = assert_test(
                "bulk_receive_{$number}",
                $received !== null && is_string($received['entryId']) && $received['entryId'] !== '',
                "Bulk entry {$number} did not reach the handler with an entry ID",
            );
        }

        return report($tests);
    },
    'GET /test/pubsub/bulk-raw' => static function () use ($pubSubHandler): array {
        $tests = [];
        $payload = ['message' => 'raw', 'test_id' => uniqid('', true)];

        // The publisher's rawPayload skips the CloudEvent envelope; the subscription's rawPayload makes the sidecar
        // deliver the payload bytes base64-encoded in each bulk entry.
        $pubSubHandler->publish('pubsub', 'test_bulk_raw_topic', $payload, ['rawPayload' => 'true']);

        $received = await_record(
            'bulk-raw',
            static fn(array $entry): bool => is_string($entry['data'])
                && (json_decode($entry['data'], true)['test_id'] ?? null) === $payload['test_id'],
        );
        $tests[] = assert_test(
            'bulk_raw_receive',
            $received !== null && is_string($received['entryId']),
            'The raw bulk entry did not reach the handler',
        );
        $tests[] = assert_test(
            'bulk_raw_payload',
            $received !== null && json_decode($received['data'], true) === $payload,
            'Expected the decoded payload ' . json_encode($payload) . ', got ' . json_encode($received['data'] ?? null),
        );

        return report($tests);
    },
    'GET /test/pubsub/encoded-route' => static function () use ($http): array {
        $tests = [];
        $testId = uniqid('', true);

        // The default route of this topic is /dapr/pubsub/pubsub/test%3Aencoded. A colon is legal in a path segment,
        // so publish with it as is: the sidecar reads the topic from the raw path and does not necessarily decode %3A,
        // which would publish to a different topic than the one the app subscribed to.
        $response = $http->post('/v1.0/publish/pubsub/test:encoded', [
            'json' => ['message' => 'encoded', 'test_id' => $testId],
            'http_errors' => false,
        ]);
        $tests[] = assert_test(
            'publish',
            $response->getStatusCode() === 204,
            'Failed to publish event: ' . $response->getStatusCode() . ' ' . $response->getBody(),
        );

        $received = await_record(
            'encoded',
            static fn(array $entry): bool => ($entry['data']['test_id'] ?? null) === $testId,
        );
        $tests[] = assert_test(
            'encoded_route_receive',
            $received !== null && $received['topic'] === 'test:encoded',
            'Subscriber did not receive an event on a topic whose default route needs percent-encoding',
        );

        return report($tests);
    },
    'GET /test/invoke' => static function () use ($invokeHandler): array {
        $tests = [];

        $response = $invokeHandler->invokeMethod('POST', new AppId('dev'), 'say_something', ['message' => 'hello']);
        $body = json_decode((string) $response->getBody()->getContents(), true);
        $tests[] = assert_test(
            'invoke_say_something',
            ($body['echo'] ?? '') === 'hello',
            "Expected echo 'hello', got '" . ($body['echo'] ?? '') . "'",
        );

        $response = $invokeHandler->invokeMethod('POST', new AppId('dev'), 'test_json', ['value' => 42]);
        $body = json_decode((string) $response->getBody()->getContents(), true);
        $tests[] = assert_test(
            'invoke_test_json',
            ($body['doubled'] ?? 0) === 84,
            'Expected doubled 84, got ' . ($body['doubled'] ?? ''),
        );

        return report($tests);
    },
    'POST /say_something' => static function (ServerRequestInterface $request): array {
        $body = json_decode((string) $request->getBody(), true);
        return ['echo' => $body['message'] ?? ''];
    },
    'POST /test_json' => static function (ServerRequestInterface $request): array {
        $body = json_decode((string) $request->getBody(), true);
        return ['doubled' => ($body['value'] ?? 0) * 2];
    },
    'GET /test/binding' => static function (): array {
        $tests = [];
        $startedAt = microtime(true);

        // The cron component fires every second, so wait for a firing that happened after this test began.
        $received = await_record('cron', static fn(array $entry): bool => $entry['at'] >= $startedAt, 10.0);
        $tests[] = assert_test(
            'cron_binding',
            $received !== null && $received['name'] === 'cron',
            'Cron binding did not reach its handler',
        );
        // Dapr 1.19 (send.go) posts a cron tick with an empty body and Content-Type application/json; the component's
        // timeZone and readTimeUTC metadata arrive as headers and are recorded under `metadata` but not asserted.
        $tests[] = assert_test(
            'cron_payload',
            $received !== null
                && $received['data'] === ''
                && str_starts_with((string) $received['contentType'], 'application/json'),
            'Unexpected cron payload: ' . json_encode($received),
        );

        return report($tests);
    },
    'GET /test/jobs' => static function () use ($jobsHandler): array {
        $tests = [];
        $data = ['message' => 'hello job', 'test_id' => uniqid('', true)];

        $jobsHandler->schedule(name: 'integration-test-job', data: $data, dueTime: '3s', overwrite: true);

        $received = await_record(
            'job',
            static fn(array $entry): bool => ($entry['data']['test_id'] ?? null) === $data['test_id'],
            20.0,
        );
        $tests[] = assert_test(
            'job_callback',
            $received !== null && $received['name'] === 'integration-test-job' && $received['data'] === $data,
            'The job callback did not arrive with its name and data: ' . json_encode($received),
        );

        return report($tests);
    },
    'GET /test/configuration' => static function () use ($configurationHandler): array {
        // Dapr answers 204 without a body when none of the requested keys exist
        $key = 'missing-' . uniqid('', true);
        $sync = $configurationHandler->get('configstore', [$key]);
        // the same call inside a group suspends its task instead of blocking
        $grouped = \Dapr\Concurrency\Concurrent::all(static fn(): array => $configurationHandler->get('configstore', [$key]))[0];

        return report([
            assert_test('missing key', $sync === [], 'Expected no items, got ' . json_encode($sync)),
            assert_test('missing key, in a group', $grouped === [], 'Expected no items, got ' . json_encode($grouped)),
        ]);
    },
    'GET /do_tests' => static function () use ($invokeHandler): array {
        $results = [];
        $testRoutes = [
            'test/actors',
            'test/actors/callbacks',
            'test/state',
            'test/state/concurrency',
            'test/state/transactions',
            'test/pubsub',
            'test/pubsub/bulk',
            'test/pubsub/bulk-raw',
            'test/pubsub/encoded-route',
            'test/invoke',
            'test/binding',
            'test/jobs',
            'test/configuration',
        ];

        foreach ($testRoutes as $route) {
            try {
                $response = $invokeHandler->invokeMethod('GET', new AppId('dev'), $route);
                $results[$route] = json_decode((string) $response->getBody()->getContents(), true);
            } catch (\Throwable $e) {
                $results[$route] = ['passed' => false, 'error' => $e->getMessage()];
            }
        }

        $passed = !in_array(false, array_map(static fn(array $result): bool => $result['passed'] ?? false, $results), true);

        return ['passed' => $passed, 'results' => $results];
    },
];

$handler = new DaprAppBuilder()
    ->actors(['SimpleActor' => SimpleActor::class])
    ->logger($logger)
    ->httpClient($http)
    ->reentrancyTokenContext($tokenContext)
    ->topic(new Subscription('pubsub', 'test_topic', '/testsub'), topic_recorder('topic'))
    ->topic(new Subscription('pubsub', 'test_bulk_topic', bulkSubscribe: $bulk), topic_recorder('bulk'))
    ->topic(
        new Subscription('pubsub', 'test_bulk_raw_topic', metadata: ['rawPayload' => 'true'], bulkSubscribe: $bulk),
        topic_recorder('bulk-raw'),
    )
    ->topic(new Subscription('pubsub', 'test:encoded'), topic_recorder('encoded'))
    ->binding('cron', static function (BindingEvent $event): void {
        record_latest('cron', [
            'name' => $event->name,
            'data' => $event->data,
            'contentType' => $event->contentType,
            'metadata' => $event->metadata,
        ]);
    })
    ->job('integration-test-job', static function (JobEvent $job): void {
        record('job', ['name' => $job->name, 'data' => $job->data, 'body' => $job->body]);
    })
    // The app's own routes (`/test/*`, `/do_tests`, service-invocation targets): the Dapr handler hands everything it
    // does not own to this.
    ->fallback(new readonly class($routes) implements RequestHandlerInterface {
        /**
         * @param array<string, Closure(ServerRequestInterface): array> $routes keyed by "METHOD /path"
         */
        public function __construct(
            private array $routes,
        ) {}

        #[\Override]
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $route = $this->routes[$request->getMethod() . ' ' . $request->getUri()->getPath()] ?? null;
            $status = $route === null ? 404 : 200;
            $body = $route === null
                ? ['errorCode' => 'ERR_NOT_FOUND', 'message' => 'No such route']
                : $route($request);

            return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        }
    })
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
