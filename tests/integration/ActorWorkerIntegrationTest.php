<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\ActorWorker;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\SidecarConfig;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\State\Attributes\StateStore;
use PHPUnit\Framework\TestCase;

#[ActorInterface]
interface StreamedTally
{
    public function add(int $number): int;

    public function addTo(string $other): int;

    public function schedule(): void;

    public function tick(mixed $data = null): void;

    public function fail(): void;
}

#[StateStore('statestore', \Dapr\Consistency\Consistency::StrongFirstWrite)]
final class StreamedTallyState extends ActorState
{
    public int $total = 0;
}

final class StreamedTallyActor extends AbstractActor implements StreamedTally
{
    /** @var list<string> */
    public static array $fired = [];

    public function __construct(
        string $id,
        private readonly StreamedTallyState $state,
        private readonly ActorHandler $actors,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'StreamedTally';
    }

    #[\Override]
    public function add(int $number): int
    {
        return $this->state->total += $number;
    }

    #[\Override]
    public function addTo(string $other): int
    {
        return new ActorProxy($this->actors)->get(StreamedTally::class, $other)->add(10);
    }

    #[\Override]
    public function schedule(): void
    {
        $this->createReminder(new Reminder('wake', new DateInterval('PT0S'), ['text' => 'ü']));
        $this->createTimer(new Timer('tick', new DateInterval('PT0S'), new DateInterval('PT0S'), 'tick', [1]));
    }

    #[\Override]
    public function tick(mixed $data = null): void
    {
        self::$fired[] = 'timer ' . json_encode($data, JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void
    {
        self::$fired[] = "reminder {$name} " . json_encode($data->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    #[\Override]
    public function fail(): void
    {
        throw new RuntimeException('broken');
    }
}

/**
 * Actors that a real sidecar without an app port calls over a stream.
 */
class ActorWorkerIntegrationTest extends TestCase
{
    public function testTheWorkerHostsActors(): void
    {
        $sidecar = new SidecarConfig(
            grpcEndpoint: 'localhost:' . (getenv('DAPR_TEST_ACTOR_GRPC_PORT') ?: 50_011),
        );
        $port = (int) (getenv('DAPR_TEST_ACTOR_HTTP_PORT') ?: 3501);
        $client = DaprClient::create(httpClient: DaprHttpClient::sidecar($port, timeout: 20.0));
        $client->sidecar->awaitSidecarStarted(maxRetries: 30);
        $app = new DaprAppBuilder()
            ->daprClient($client)
            ->actorConfig(new ActorConfig(['StreamedTally' => StreamedTallyActor::class]))
            ->build();
        $worker = ActorWorker::inProcess($app, sidecar: $sidecar);

        Concurrent::race(
            static fn() => Concurrent::all($worker->run(...), static function () use ($client, $worker): void {
                self::callActors($client);
                $worker->stop();
            }),
            static function (): void {
                Concurrent::delay(45.0);
                self::fail('Expected the actors to answer within 45 seconds');
            },
        );
    }

    private static function callActors(DaprClient $client): void
    {
        $run = bin2hex(random_bytes(4));
        $tally = static fn(string $id): StreamedTally => new ActorProxy($client->actor)->get(
            StreamedTally::class,
            "{$id} {$run}",
        );
        for ($try = 1; !in_array('StreamedTally', self::hostedTypes($client), true); $try++) {
            self::assertLessThan(100, $try, 'The sidecar did not register the actor type');
            Concurrent::delay(0.1);
        }

        self::assertSame([5, 7], [$tally('a')->add(5), $tally('a')->add(2)]);
        self::assertSame(10, $tally('a')->addTo("b {$run}"));
        self::assertSame(array_fill(0, 8, 10), Concurrent::all(...array_map(
            static fn(int $id): Closure => static fn(): int => $tally("c{$id}")->addTo("d{$id} {$run}"),
            range(1, 8),
        )));
        try {
            $tally('a')->fail();
            self::fail('Expected the failure of the actor to reach the caller');
        } catch (DaprException $failure) {
            self::assertSame(500, $failure->getStatusCode());
        }

        $later = new DateInterval('PT1H');
        $reference = new ActorReference("a {$run}", 'StreamedTally');
        $client->actor->createActorTimer($reference, new Timer('later', $later, $later, 'tick', ['n' => 1]));
        $client->actor->createActorReminder($reference, new Reminder('later', $later, 'text'));
        [$timer] = $client->actor->listActorTimers($reference);
        [$reminder] = $client->actor->listActorReminders($reference);
        self::assertSame(['later', 1, 'tick', ['n' => 1]], [$timer->name, $timer->period->h, $timer->callback, $timer->data]);
        self::assertSame(['later', 1, 'text'], [$reminder->name, $reminder->dueTime->h, $reminder->data]);
        $client->actor->deleteActorTimer($reference, 'later');
        $client->actor->deleteActorReminder($reference, 'later');
        self::assertNull($client->actor->getActorTimer($reference, 'later'));
        self::assertNull($client->actor->getActorReminder($reference, 'later'));

        StreamedTallyActor::$fired = [];
        $tally('a')->schedule();
        for ($try = 0; $try < 200 && count(StreamedTallyActor::$fired) < 2; $try++) {
            Concurrent::delay(0.05);
        }
        self::assertEqualsCanonicalizing(['reminder wake {"text":"ü"}', 'timer [1]'], StreamedTallyActor::$fired);
    }

    /**
     * @return list<string>
     */
    private static function hostedTypes(DaprClient $client): array
    {
        return array_column($client->metadata->get()->actors, 'type');
    }
}
