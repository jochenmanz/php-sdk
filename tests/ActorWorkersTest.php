<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorState;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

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
 * Two long-running workers that serve the same app: the sidecar sends each actor call to either of them.
 */
class ActorWorkersTest extends TestCase
{
    public function testWorkersThatDropActorsAfterATurnSeeEachOthersWrites(): void
    {
        $sidecar = $this->sidecar();
        [$one, $two] = [$this->worker($sidecar, false), $this->worker($sidecar, false)];

        self::assertSame([1, 2, 3, 4], array_map($this->increment(...), [$one, $two, $one, $two]));
    }

    public function testASingleWorkerKeepsActorsBetweenTurnsByDefault(): void
    {
        WorkersCounter::$activations = 0;
        $worker = $this->worker($this->sidecar(), true);

        self::assertSame([1, 2, 3], array_map($this->increment(...), [$worker, $worker, $worker]));
        self::assertSame(1, WorkersCounter::$activations);
    }

    private function increment(DaprAppHandler $worker): int
    {
        $response = $worker->handle(new ServerRequest('PUT', '/actors/Counter/a/method/increment'));
        self::assertSame(200, $response->getStatusCode());

        return (int) (string) $response->getBody();
    }

    private function worker(FakeSidecar $sidecar, bool $keepActive): DaprAppHandler
    {
        return new DaprAppBuilder()
            ->daprClient($sidecar->client())
            ->actorConfig(new ActorConfig(['Counter' => WorkersCounter::class], keepActive: $keepActive))
            ->build();
    }

    private function sidecar(): FakeSidecar
    {
        $stored = null;

        return new FakeSidecar()
            ->respond('GET', '/v1.0/actors/Counter/a/state/count', static function () use (&$stored): ?int {
                return $stored;
            })
            ->respond('POST', '/v1.0/actors/Counter/a/state', static function (RecordedRequest $request) use (
                &$stored,
            ): null {
                $stored = $request->json()[0]['request']['value'];

                return null;
            });
    }
}
