<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Internal\Cache\MemoryCache;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\SuspendingJson;
use Dapr\Tests\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SiblingState extends ActorState
{
    public string $typed = '';
    public ?string $name = null;
    public mixed $payload = null;
    public ?SlowItem $item = null;
}

final readonly class SlowItem
{
    public function __construct(
        public string $v,
    ) {}

    public static function fromArray(array $data): self
    {
        Concurrent::delay(0.001);

        return new self((string) $data['v']);
    }
}

final class ActorStateConcurrencyTest extends TestCase
{
    private VirtualSidecar $sidecar;

    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    public function testTwoReadsOfOneUncachedPropertyBothSeeTheValue(): void
    {
        $state = $this->state(['typed' => 3]);

        $reads = Concurrent::all(static fn(): string => $state->typed, static fn(): string => $state->typed);

        self::assertSame(['old', 'old'], $reads);
    }

    public function testTwoReadsOfOnePropertyWhoseHydrationWaitsBothSeeTheValue(): void
    {
        $state = $this->state([]);

        $reads = Concurrent::all(static fn(): string => $state->item->v, static fn(): string => $state->item->v);

        self::assertSame(['x', 'x'], $reads);
    }

    public function testTwoIssetOfOneExistingUncachedPropertyBothSayYes(): void
    {
        $state = $this->state(['name' => 3]);

        $answers = Concurrent::all(static fn(): bool => isset($state->name), static fn(): bool => isset($state->name));

        self::assertSame([true, true], $answers);
    }

    public function testAnAssignmentWhileAnotherTaskReadsTheKeyIsNotOverwrittenByTheRead(): void
    {
        $state = $this->state(['name' => 3]);

        Concurrent::all(static fn(): ?string => $state->name, static function () use ($state): void {
            $state->name = 'new';
            $state->saveState();
        });

        self::assertSame('new', $this->committed(), 'Sidecar should receive the assignment');
        self::assertSame(
            'new',
            $state->name,
            'Next turn should read the committed value, not the stale fetched value',
        );
    }

    public function testAWriteWhileACommitIsInFlightIsRefusedAndNothingIsLost(): void
    {
        $state = $this->state(['state' => 3]);
        $refused = null;

        Concurrent::all(static function () use ($state): void {
            $state->name = 'first';
            $state->saveState();
        }, static function () use ($state, &$refused): void {
            try {
                $state->name = 'second';
            } catch (IllegalStateTransition $transition) {
                $refused = $transition;
            }
        });

        self::assertNotNull($refused, 'Write racing a commit must be rejected, not silently dropped');
        self::assertSame('first', $this->committed());
        self::assertSame('first', $state->name);
        self::assertCount(1, $this->commits(), 'No second commit should be sent');
        $state->name = 'third';
        $state->saveState();
        self::assertSame('third', $this->committed(), 'State should be writable again after commit finishes');
    }

    public function testAWriteWhileTheCommitIsBeingBuiltIsRefusedAndNothingIsLost(): void
    {
        $state = $this->state([]);
        $refused = null;

        Concurrent::all(static function () use ($state): void {
            $state->payload = new SuspendingJson('first');
            $state->saveState();
        }, static function () use ($state, &$refused): void {
            try {
                $state->name = 'second';
            } catch (IllegalStateTransition $transition) {
                $refused = $transition;
            }
        });

        self::assertNotNull($refused, 'Write during commit serialization must be rejected, not dropped');
        self::assertSame(
            [[['operation' => 'upsert', 'request' => ['key' => 'payload', 'value' => 'first']]]],
            $this->commits(),
        );
        $state->name = 'second';
        $state->saveState();
        self::assertSame('second', $this->committed(), 'State should be writable again after commit finishes');
    }

    public function testASaveOrRollbackWhileACommitIsInFlightIsRefused(): void
    {
        $state = $this->state(['state' => 3]);
        $refused = [];

        Concurrent::all(static function () use ($state): void {
            $state->name = 'first';
            $state->saveState();
        }, static function () use ($state, &$refused): void {
            foreach (['saveState', 'rollBack'] as $method) {
                try {
                    $state->{$method}();
                } catch (IllegalStateTransition) {
                    $refused[] = $method;
                }
            }
        });

        self::assertSame(['saveState', 'rollBack'], $refused);
        self::assertCount(1, $this->commits());
    }

    public function testAFailedCommitKeepsItsOperationsAndMakesTheStateWritableAgain(): void
    {
        $state = $this->state(['state' => 1], refuseCommits: 1);
        $state->name = 'first';

        try {
            Concurrent::all(static fn() => $state->saveState());
            self::fail('Expected commit to fail');
        } catch (DaprException) {
        }
        $state->saveState();

        self::assertSame('first', $this->committed(), 'Pending operations must be retained for retry');
    }

    public function testACancelledCommitMakesTheStateWritableAgain(): void
    {
        $state = $this->state(['state' => 9, 'bad' => 1], failing: ['bad']);
        $cancelled = false;

        try {
            Concurrent::all(static function () use ($state, &$cancelled): void {
                $state->name = 'first';
                try {
                    $state->saveState();
                } catch (TaskCancelled $thrown) {
                    $cancelled = true;

                    throw $thrown;
                }
            }, fn() => new StateHandler($this->sidecar)->get('s', 'bad'));
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertTrue($cancelled);
        $state->name = 'again';
        $state->rollBack();
        self::assertSame('old', $state->name, 'State should accept writes and rollbacks after a cancelled commit');
    }

    /**
     * @param array<string, int> $latency
     * @param list<string> $failing
     */
    private function state(array $latency, array $failing = [], int $refuseCommits = 0): SiblingState
    {
        $this->sidecar = new VirtualSidecar($latency, $failing, answers: static function (string $path) use (
            &$refuseCommits,
        ): array {
            if (str_ends_with($path, '/state/item')) {
                return [200, '{"v":"x"}', ['Content-Type' => 'application/json']];
            }
            if (!str_ends_with($path, '/state')) {
                return [200, '"old"', ['Content-Type' => 'application/json']];
            }

            return $refuseCommits-- > 0 ? [500, '{"errorCode":"ERR_BOOM","message":"no"}'] : [204, ''];
        });
        Scheduler::get()->attach($this->sidecar);
        $reference = new ActorReference('id', 'Type');
        $state = new SiblingState(new ActorHandler($this->sidecar), new NullLogger());
        $state->init($reference, new MemoryCache($reference, 'sibling'));

        return $state;
    }

    /** @return list<array{operation: string, request: array{key: string, value?: mixed}}> */
    private function commits(): array
    {
        $commits = [];
        foreach ($this->sidecar->bodies as $index => $body) {
            if ($this->sidecar->requested[$index] === 'state') {
                $commits[] = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $commits;
    }

    private function committed(): mixed
    {
        $last = array_values(array_slice($this->commits(), -1))[0] ?? [];

        return $last[0]['request']['value'] ?? null;
    }
}
