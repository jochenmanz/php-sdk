<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\Cache\FileCache;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Throwable;

#[ActorInterface]
interface WorkersCounterApi
{
    public function increment(): int;
}

final class WorkersCounterState extends ActorState
{
    public int $count = 0;
}

final class WorkersCounter extends AbstractActor implements WorkersCounterApi
{
    public static int $activations = 0;

    public function __construct(
        string $id,
        private WorkersCounterState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'Counter';
    }

    #[\Override]
    public function onActivation(): void
    {
        self::$activations++;
    }

    #[\Override]
    public function increment(): int
    {
        return ++$this->state->count;
    }
}

/**
 * Two long-running workers serving the same app; the sidecar routes each actor call to either one.
 */
class ActorWorkersTest extends TestCase
{
    private ?int $stored = null;

    public function testByDefaultWorkersSeeEachOthersWrites(): void
    {
        $sidecar = $this->sidecar();
        [$one, $two] = [$this->worker($sidecar), $this->worker($sidecar)];

        self::assertSame([1, 2, 3, 4], array_map(fn(DaprAppHandler $worker): int => $this->increment($worker), [$one, $two, $one, $two]));
    }

    public function testAFileCacheIsNotStaleAfterACommitWhoseAnswerWasLost(): void
    {
        $sidecar = $this->sidecar();
        $id = 'lost-' . bin2hex(random_bytes(4));
        $this->share($sidecar, $id);
        $worker = fn(): DaprAppHandler => $this->worker($sidecar, cacheClass: FileCache::class);
        self::assertSame(1, $this->increment($worker(), $id));

        // The sidecar applies the second increment, but its response is lost
        $sidecar->respondOnce('POST', "/v1.0/actors/Counter/{$id}/state", function (RecordedRequest $request): Throwable {
            $this->stored = $request->json()[0]['request']['value'];

            return new SidecarUnavailable('timed out');
        });
        $lost = $worker()->handle(new ServerRequest('PUT', "/actors/Counter/{$id}/method/increment"));
        self::assertSame(500, $lost->getStatusCode());

        self::assertSame(3, $this->increment($worker(), $id), 'Next worker should read the state held by the sidecar');
        new FileCache(new ActorReference($id, 'Counter'), '')->clearActor('Counter', $id);
    }

    public function testASingleWorkerCanKeepActorsBetweenTurns(): void
    {
        WorkersCounter::$activations = 0;
        $worker = $this->worker($this->sidecar(), keepActive: true);

        self::assertSame([1, 2, 3], array_map(fn(DaprAppHandler $worker): int => $this->increment($worker), [$worker, $worker, $worker]));
        self::assertSame(1, WorkersCounter::$activations);
    }

    private function increment(DaprAppHandler $worker, string $id = 'a'): int
    {
        $response = $worker->handle(new ServerRequest('PUT', "/actors/Counter/{$id}/method/increment"));
        self::assertSame(200, $response->getStatusCode());

        return (int) (string) $response->getBody();
    }

    /** @param mixed ...$config additional ActorConfig arguments */
    private function worker(FakeSidecar $sidecar, mixed ...$config): DaprAppHandler
    {
        return new DaprAppBuilder()
            ->daprClient($sidecar->client())
            ->actorConfig(new ActorConfig(['Counter' => WorkersCounter::class], ...$config))
            ->build();
    }

    private function sidecar(): FakeSidecar
    {
        $sidecar = new FakeSidecar();
        $this->share($sidecar, 'a');

        return $sidecar;
    }

    /** Configures the fake sidecar to persist state for one actor. */
    private function share(FakeSidecar $sidecar, string $id): void
    {
        $sidecar
            ->respond('GET', "/v1.0/actors/Counter/{$id}/state/count", fn(): ?int => $this->stored)
            ->respond('POST', "/v1.0/actors/Counter/{$id}/state", function (RecordedRequest $request): null {
                $this->stored = $request->json()[0]['request']['value'];

                return null;
            });
    }
}
