<?php

declare(strict_types=1);

/*
 * What the load tests run, shared by worker.php, web.php and run.php. Every handler counts in Redis what it has done, so
 * that run.php can compare it with what was asked for.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorState;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\TopicEvent;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\PubSub\Subscription;
use Dapr\State\StateItem;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use Psr\Log\AbstractLogger;

putenv('DAPR_HTTP_PORT=' . (getenv('DAPR_HTTP_PORT') ?: '3599'));
putenv('DAPR_GRPC_PORT=' . (getenv('DAPR_GRPC_PORT') ?: '20999'));
putenv('APP_API_TOKEN=' . (getenv('APP_API_TOKEN') ?: 'load'));

/** The few Redis commands that the counters need. Reconnects, because some tests restart Redis. */
final class Redis1
{
    /** @var resource|null */
    private $socket = null;

    public function call(string|int ...$arguments): mixed
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                $this->socket ??= @stream_socket_client(
                    'tcp://127.0.0.1:' . (getenv('REDIS_PORT') ?: '20979'),
                    timeout: 2.0,
                ) ?: throw new RuntimeException('No connection to Redis');
                $command = '*' . count($arguments) . "\r\n";
                foreach ($arguments as $argument) {
                    $command .= '$' . strlen((string) $argument) . "\r\n{$argument}\r\n";
                }
                if (@fwrite($this->socket, $command) === false) {
                    throw new RuntimeException('Redis has closed the connection');
                }

                return $this->reply();
            } catch (RuntimeException|ErrorException $failure) {
                $this->socket = null;
                if ($attempt >= 100) {
                    throw $failure;
                }
                usleep(100_000);
            }
        }
    }

    private function reply(): mixed
    {
        $line = fgets($this->socket);
        if ($line === false) {
            throw new RuntimeException('Redis has closed the connection');
        }
        $value = substr($line, 1, -2);

        return match ($line[0]) {
            '+' => $value,
            ':' => (int) $value,
            '$' => $value === '-1' ? null : substr($this->read((int) $value + 2), 0, -2),
            '*' => $value === '-1' ? null : array_map(fn(): mixed => $this->reply(), array_fill(0, (int) $value, null)),
            default => throw str_starts_with($value, 'LOADING')
                ? new RuntimeException($value)
                : new LogicException("Redis: {$value}"),
        };
    }

    private function read(int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $part = fread($this->socket, $length - strlen($bytes));
            if ($part === false || $part === '' && feof($this->socket)) {
                throw new RuntimeException('Redis has closed the connection');
            }
            $bytes .= $part;
        }

        return $bytes;
    }
}

function redis(): Redis1
{
    static $redis = new Redis1();

    return $redis;
}

/** Several scenarios may run at the same time, each with its own counters. */
function counter(string $set): string
{
    return 'load:' . getenv('LOAD_RUN') . ":{$set}";
}

/** Counts a finished unit of work, and prints the memory of the process every `REPORT` units. */
function done(string $set, string $id): void
{
    static $units = 0;
    static $every = (int) (getenv('REPORT') ?: 0);
    $times = redis()->call('HINCRBY', counter($set), $id, 1);
    if ($times > 1) {
        logger()->warning('{set} {id} handled {times} times', compact('set', 'id', 'times'));
    }
    if ($every > 0 && (++$units % $every) === 0) {
        report((string) $units);
    }
}

function report(string $label): void
{
    $usage = memory_get_usage();
    preg_match('/VmRSS:\s+(\d+)/', (string) file_get_contents('/proc/self/status'), $rss);
    $cpu = getrusage();
    fprintf(
        STDERR,
        "memory %8s units  %7.0f KiB used  %7.0f KiB RSS  %6.2f s CPU\n",
        $label,
        $usage / 1024,
        (float) $rss[1],
        $cpu['ru_utime.tv_sec'] + $cpu['ru_stime.tv_sec'] + (($cpu['ru_utime.tv_usec'] + $cpu['ru_stime.tv_usec']) / 1e6),
    );
}

#[ActorInterface]
interface ILoadCounter
{
    /** @param string $call unique, to notice a call that is executed twice */
    public function add(string $call): int;

    public function addSlowly(string $call): int;

    public function relay(string $target): int;

    public function get(): int;

    public function echo(string $payload): string;
}

final class LoadCounterState extends ActorState
{
    public int $count = 0;
}

final class LoadCounter extends AbstractActor implements ILoadCounter
{
    public function __construct(
        string $id,
        private LoadCounterState $state,
    ) {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'LoadCounter';
    }

    public function add(string $call): int
    {
        $this->state->count++;
        done('calls', $call);

        return $this->state->count;
    }

    public function addSlowly(string $call): int
    {
        $count = $this->state->count;
        Concurrent::delay(0.05);
        $this->state->count = $count + 1;
        done('calls', $call);

        return $this->state->count;
    }

    public function relay(string $target): int
    {
        [$id, $call] = explode('/', $target);

        return new ActorProxy(client()->actor)->get(ILoadCounter::class, $id, 'LoadCounter')->add($call);
    }

    public function get(): int
    {
        return $this->state->count;
    }

    public function echo(string $payload): string
    {
        return $payload;
    }
}

function client(): DaprClient
{
    static $client = DaprClient::create();

    return $client;
}

/** `$data['work']`: `none`, `state` (one call to the sidecar), or seconds to wait, or `block:` and seconds to block. */
function work(array $data): void
{
    $work = (string) ($data['work'] ?? 'none');
    match (true) {
        $work === 'none' => null,
        $work === 'state' => client()->state->save('statestore', new StateItem("event-{$data['id']}", $data['id'])),
        str_starts_with($work, 'block:') => usleep((int) (1e6 * (float) substr($work, 6))),
        default => Concurrent::delay((float) $work),
    };
}

function registry(): Registry
{
    return new Registry()
        ->activity('Add', static function (ActivityContext $context, array $input): int {
            work(['id' => $context->getInstanceId(), ...$input]);
            done('activities', "{$context->getInstanceId()}/{$context->getTaskId()}");

            return $input['a'] + $input['b'];
        })
        ->activity('Blob', static fn(ActivityContext $context, int $size): string => str_repeat('x', $size))
        ->workflow('Chain', static function (WorkflowContext $context, array $input): Generator {
            $sum = 0;
            for ($i = 1; $i <= $input['steps']; $i++) {
                $sum = yield $context->callActivity('Add', ['a' => $sum, 'b' => $i, 'work' => $input['work'] ?? 'none']);
            }

            return $sum;
        })
        ->workflow('FanOut', static function (WorkflowContext $context, array $input): Generator {
            return array_sum(yield $context->whenAll(array_map(
                static fn(int $i) => $context->callActivity('Add', ['a' => $i, 'b' => 0]),
                range(1, $input['steps']),
            )));
        })
        ->workflow('Blobs', static function (WorkflowContext $context, array $input): Generator {
            $length = 0;
            for ($i = 0; $i < $input['steps']; $i++) {
                $length += strlen(yield $context->callActivity('Blob', $input['size']));
            }

            return $length;
        });
}

function logger(): AbstractLogger
{
    return new class() extends AbstractLogger {
        #[\Override]
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            if ($level === 'debug') {
                return;
            }
            $values = [];
            foreach ($context as $name => $value) {
                $values["{{$name}}"] = is_scalar($value) ? (string) $value : get_debug_type($value);
            }
            fprintf(STDERR, "%s %s: %s\n", date('H:i:s'), $level, strtr((string) $message, $values));
        }
    };
}

/** @param list<string> $topics */
function app(array $topics): DaprAppHandler
{
    $builder = new DaprAppBuilder()
        ->actorConfig(new ActorConfig(['LoadCounter' => LoadCounter::class], keepActive: getenv('KEEP') === '1'))
        ->daprClient(client())
        ->logger(logger())
        ->workflows(registry());
    foreach ($topics as $topic) {
        $builder->topic(new Subscription(getenv('BROKER') ?: 'pubsub', $topic), static function (TopicEvent $event): void {
            $data = $event->event->data;
            work($data);
            done('events', (string) $data['id']);
        });
    }

    return $builder->build();
}
