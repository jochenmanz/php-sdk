<?php

declare(strict_types=1);

use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Mocks\SuspendingJson;
use Dapr\Mocks\VirtualSidecar;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateManager;
use Dapr\State\TransactionalState;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[StateStore('store')]
final class VisitsState extends TransactionalState
{
    public int $visits = 0;
    public mixed $payload = null;
}

/**
 * A task writes to a transactional state while another waits for `begin()` to read it.
 */
final class TransactionalStateConcurrencyTest extends TestCase
{
    private VirtualSidecar $sidecar;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new VirtualSidecar(['bulk' => 3]);
        Scheduler::get()->attach($this->sidecar);
    }

    public function testAWriteWhileTheFirstReadIsPendingIsRefusedNotLost(): void
    {
        $state = $this->state();

        $refused = $this->writeDuring(static fn() => $state->begin(), $state);

        self::assertInstanceOf(IllegalStateTransition::class, $refused);
        self::assertSame(1, $state->visits, 'the loaded value stands');
        $state->commit();
        self::assertSame(['bulk'], $this->sidecar->requested, 'nothing was written, so commit sent nothing');
    }

    public function testAWriteWhileAReloadIsPendingIsRefusedNotLost(): void
    {
        $state = $this->state();
        $state->begin();
        $state->visits = 5;

        $refused = $this->writeDuring(static fn() => $state->begin(), $state);

        self::assertInstanceOf(IllegalStateTransition::class, $refused);
        self::assertSame(1, $state->visits, 'the reload replaced the value, and no write got lost in between');
    }

    public function testAWriteWhileTheCommitIsBeingBuiltIsRefusedNotLost(): void
    {
        $state = $this->state();
        $state->begin();
        $state->payload = new SuspendingJson('first');

        $refused = $this->writeDuring(static fn() => $state->commit(), $state);

        self::assertInstanceOf(IllegalStateTransition::class, $refused);
        $transaction = json_decode((string) end($this->sidecar->bodies), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['payload'], array_column(array_column($transaction['operations'], 'request'), 'key'));
    }

    public function testBeginStillLoadsAndCommitSendsWhatWasWrittenAfterwards(): void
    {
        $state = $this->state();
        $state->begin();
        $state->visits = 7;
        $state->commit();

        self::assertCount(2, $this->sidecar->bodies);
        self::assertStringContainsString('"visits"', $this->sidecar->bodies[1]);
        self::assertStringContainsString('7', $this->sidecar->bodies[1]);
    }

    public function testBeginRejectsAValueOfTheWrongTypeEvenWhenPhpCouldCoerceItAndKeepsTheOpenTransaction(): void
    {
        $mock = new MockHandler([
            new Response(200, body: '[{"key":"visits","data":1,"etag":"1"}]'),
            new Response(200, body: '[{"key":"visits","data":"42","etag":"2"}]'), // a string for an int property
            new Response(204),
        ]);
        $http = new Client(['handler' => HandlerStack::create($mock)]);
        $state = new VisitsState(new StateManager(new StateHandler(new GuzzleTransport($http))), new NullLogger());
        $state->begin();
        $state->visits = 5;

        try {
            $state->begin();
            self::fail('the string must not be accepted for an int property');
        } catch (\TypeError) {
        }

        self::assertSame(5, $state->visits, 'the open transaction and its value survive the failed reload');
        $state->commit();
        self::assertSame(0, $mock->count(), 'all three requests were made: the pending write was committed');
    }

    private function writeDuring(\Closure $read, VisitsState $state): ?\Throwable
    {
        $refused = null;
        Concurrent::all($read, static function () use ($state, &$refused): void {
            try {
                $state->visits = 42;
            } catch (\Throwable $failure) {
                $refused = $failure;
            }
        });

        return $refused;
    }

    private function state(): VisitsState
    {
        return new VisitsState(new StateManager(new StateHandler($this->sidecar)), new NullLogger());
    }
}
