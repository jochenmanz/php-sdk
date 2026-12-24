<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Activating;
use Dapr\Actors\Internal\ActivationTicket;
use Dapr\Actors\Internal\Active;
use Dapr\Actors\Internal\ActorStates;
use Dapr\Actors\Internal\Evicting;
use Dapr\Actors\Internal\EvictTicket;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Actors\Internal\NestedRollbackTicket;
use Dapr\Actors\Internal\RollingBackNested;
use Dapr\Actors\Internal\SettleTicket;
use Dapr\Actors\Internal\Settling;
use Dapr\Actors\Internal\TurnExit;
use Dapr\Actors\Internal\TurnTicket;
use Dapr\Actors\Internal\UnheldLiveCollision;
use Dapr\Tests\Fixtures\KeyLedger\KeyLedgerTestActor;

final class KeyLedgerModelTest extends KeyLedgerTestCase
{
    public function testNoSequenceOfStepsBreaksTheRulesOfTheLedger(): void
    {
        $ref = new ActorReference('1', 'ModelActor');
        $key = KeyLedger::keyOf($ref);
        $states = $this->dummyStates();
        $maxTurns = 3;

        $initialSig = $this->stateSignature(new KeyLedger(), $key, []);
        $visited = [$initialSig => true];
        /** @var list<list<string>> $queue */
        $queue = [[]];
        $exploredStates = 0;
        $transitionsChecked = 0;
        /** @var array<string, true> $seenSlotTypes */
        $seenSlotTypes = [];

        while ($queue !== []) {
            $trace = array_shift($queue);
            ++$exploredStates;

            [$ledger, $env] = $this->replayTrace($trace, $ref, $states);
            $this->assertInvariants($ledger, $key, $ref, $env);

            $slot = $ledger->slot($key);
            $seenSlotTypes[$slot === null ? 'Vacant' : $slot::class] = true;

            $this->assertCanReachQuiescence($trace, $ref, $states);

            foreach ($this->availableActions($ledger, $key, $env, $maxTurns) as $action) {
                ++$transitionsChecked;
                $nextTrace = [...$trace, $action];
                [$nextLedger, $nextEnv] = $this->replayTrace($nextTrace, $ref, $states);
                $this->assertInvariants($nextLedger, $key, $ref, $nextEnv);

                $this->assertStaleTicketsDoNotMutate($nextLedger, $key, $nextEnv, $states);

                $sig = $this->stateSignature($nextLedger, $key, $nextEnv['openTurns']);
                if (!array_key_exists($sig, $visited)) {
                    $visited[$sig] = true;
                    $queue[] = $nextTrace;
                }
            }
        }

        self::assertArrayHasKey('Vacant', $seenSlotTypes);
        self::assertArrayHasKey(Activating::class, $seenSlotTypes);
        self::assertArrayHasKey(Active::class, $seenSlotTypes);
        self::assertArrayHasKey(RollingBackNested::class, $seenSlotTypes);
        self::assertArrayHasKey(Settling::class, $seenSlotTypes);
        self::assertArrayHasKey(Evicting::class, $seenSlotTypes);
        self::assertGreaterThan(30, $exploredStates);
        self::assertGreaterThan(100, $transitionsChecked);
    }

    public function testNoSequenceOfStepsLetsTwoActorsShareAnInstance(): void
    {
        $refA = new ActorReference('a', 'ModelActor');
        $refB = new ActorReference('b', 'ModelActor');
        $keyA = KeyLedger::keyOf($refA);
        $keyB = KeyLedger::keyOf($refB);
        $actor1 = new KeyLedgerTestActor('1');
        $actor2 = new KeyLedgerTestActor('2');
        $states = $this->dummyStates();

        $ledger = new KeyLedger();

        $actA = $ledger->admitTurn($refA);
        self::assertInstanceOf(ActivationTicket::class, $actA);
        $actB = $ledger->admitTurn($refB);
        self::assertInstanceOf(ActivationTicket::class, $actB);

        self::assertNull($ledger->bindInstance($actA, $actor1));
        self::assertSame($keyA, $ledger->bindInstance($actB, $actor1), 'D1 rejects actor1 for B while A holds it');
        self::assertNull($ledger->bindInstance($actB, $actor2));
        self::assertSame(2, $this->slotCount($ledger));
        self::assertSame(2, $this->holderCount($ledger));
        self::assertSame($keyA, $ledger->holderOf($actor1)?->key);
        self::assertSame($keyB, $ledger->holderOf($actor2)?->key);

        $turnA = $ledger->succeedActivation($actA, $actor1, $states);
        $turnB = $ledger->succeedActivation($actB, $actor2, $states);
        $ledger->unwind($turnA);

        self::assertNull($ledger->slot($keyA));
        self::assertNull($ledger->holderOf($actor1));
        self::assertInstanceOf(Active::class, $ledger->slot($keyB));
        self::assertSame($keyB, $ledger->holderOf($actor2)?->key);
        self::assertSame(1, $this->holderCount($ledger));

        $settleB = $ledger->leaveTurn($turnB, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settleB);
        $ledger->finishSettle($settleB);
        self::assertSame($keyB, $ledger->holderOf($actor2)?->key);

        $actA2 = $ledger->admitTurn($refA);
        self::assertInstanceOf(ActivationTicket::class, $actA2);
        self::assertNull($ledger->bindInstance($actA2, $actor1));
        $turnA2 = $ledger->succeedActivation($actA2, $actor1, $states);
        self::assertSame(2, $this->holderCount($ledger));

        $deactB = $ledger->beginDeactivateInstance($actor2, $refA);
        self::assertInstanceOf(TurnTicket::class, $deactB);
        self::assertSame($keyB, $deactB->key);
        $settleB2 = $ledger->leaveTurn($deactB, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settleB2);
        $ledger->finishSettle($settleB2);

        self::assertNull($ledger->slot($keyB));
        self::assertNull($ledger->holderOf($actor2));
        self::assertInstanceOf(Active::class, $ledger->slot($keyA));
        self::assertSame($keyA, $ledger->holderOf($actor1)?->key);
        self::assertSame(1, $this->holderCount($ledger));
        $ledger->unwind($turnA2);
    }

    /**
     * @param list<string> $trace
     * @return array{
     *     0: KeyLedger,
     *     1: array{
     *         actor1: KeyLedgerTestActor,
     *         actor2: KeyLedgerTestActor,
     *         activation: ?ActivationTicket,
     *         openTurns: array<int, TurnTicket>,
     *         rollback: ?NestedRollbackTicket,
     *         settle: ?SettleTicket,
     *         evict: ?EvictTicket,
     *         stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|EvictTicket>,
     *     }
     * }
     */
    private function replayTrace(array $trace, ActorReference $ref, ActorStates $states): array
    {
        $ledger = new KeyLedger();
        $env = [
            'actor1' => new KeyLedgerTestActor('1'),
            'actor2' => new KeyLedgerTestActor('1'),
            'activation' => null,
            'openTurns' => [],
            'rollback' => null,
            'settle' => null,
            'evict' => null,
            'stale' => [],
        ];

        foreach ($trace as $action) {
            $this->applyAction($ledger, $env, $action, $ref, $states);
        }

        return [$ledger, $env];
    }

    /**
     * @param array{
     *     actor1: KeyLedgerTestActor,
     *     actor2: KeyLedgerTestActor,
     *     activation: ?ActivationTicket,
     *     openTurns: array<int, TurnTicket>,
     *     rollback: ?NestedRollbackTicket,
     *     settle: ?SettleTicket,
     *     evict: ?EvictTicket,
     *     stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|EvictTicket>,
     * } $env
     */
    private function applyAction(
        KeyLedger $ledger,
        array &$env,
        string $action,
        ActorReference $ref,
        ActorStates $states,
    ): void {
        switch ($action) {
            case 'admitTurn':
                $res = $ledger->admitTurn($ref);
                if ($res instanceof ActivationTicket) {
                    $env['activation'] = $res;
                } else {
                    $env['openTurns'][$res->turnId] = $res;
                }
                return;

            case 'beginDeactivateInstanceHeld':
                $res = $ledger->beginDeactivateInstance($env['actor1'], $ref);
                self::assertInstanceOf(TurnTicket::class, $res);
                $env['openTurns'][$res->turnId] = $res;
                return;

            case 'beginDeactivateInstanceUnheld':
                $res = $ledger->beginDeactivateInstance($env['actor2'], $ref);
                if ($res instanceof EvictTicket) {
                    $env['evict'] = $res;
                } else {
                    self::assertInstanceOf(UnheldLiveCollision::class, $res);
                    $ledger->unwind($res);
                }
                return;

            case 'bindInstance':
                self::assertNotNull($env['activation']);
                self::assertNull($ledger->bindInstance($env['activation'], $env['actor1']));
                return;

            case 'succeedActivation':
                self::assertNotNull($env['activation']);
                $ticket = $env['activation'];
                $turn = $ledger->succeedActivation($ticket, $env['actor1'], $states);
                $env['stale'][] = $ticket;
                $env['activation'] = null;
                $env['openTurns'][$turn->turnId] = $turn;
                return;

            case 'unwindActivation':
                self::assertNotNull($env['activation']);
                $ledger->unwind($env['activation']);
                $env['stale'][] = $env['activation'];
                $env['activation'] = null;
                return;

            case 'claimDeactivationHook':
                $turn = reset($env['openTurns']);
                self::assertInstanceOf(TurnTicket::class, $turn);
                $ledger->claimDeactivationHook($turn);
                return;

            case 'leaveTurnReturned':
            case 'leaveTurnThrew':
                $turn = array_pop($env['openTurns']);
                self::assertInstanceOf(TurnTicket::class, $turn);
                $exit = $action === 'leaveTurnReturned' ? TurnExit::Returned : TurnExit::Threw;
                $decision = $ledger->leaveTurn($turn, $exit);
                $env['stale'][] = $turn;
                if ($decision instanceof NestedRollbackTicket) {
                    $env['rollback'] = $decision;
                } elseif ($decision instanceof SettleTicket) {
                    $env['settle'] = $decision;
                }
                return;

            case 'unwindTurn':
                $turn = array_pop($env['openTurns']);
                self::assertInstanceOf(TurnTicket::class, $turn);
                $ledger->unwind($turn);
                $env['stale'][] = $turn;
                return;

            case 'finishNestedRollbackOk':
            case 'finishNestedRollbackFail':
                self::assertNotNull($env['rollback']);
                $rb = $env['rollback'];
                $ok = $action === 'finishNestedRollbackOk';
                $ledger->finishNestedRollback($rb, $ok);
                $env['stale'][] = $rb;
                $env['rollback'] = null;
                return;

            case 'unwindNestedRollback':
                self::assertNotNull($env['rollback']);
                $rb = $env['rollback'];
                $ledger->unwind($rb);
                $env['stale'][] = $rb;
                $env['rollback'] = null;
                return;

            case 'finishSettle':
                self::assertNotNull($env['settle']);
                $ledger->finishSettle($env['settle']);
                $env['stale'][] = $env['settle'];
                $env['settle'] = null;
                return;

            case 'unwindSettle':
                self::assertNotNull($env['settle']);
                $settle = $env['settle'];
                $ledger->unwind($settle);
                $env['stale'][] = $settle;
                $env['settle'] = null;
                return;

            case 'unwindEvict':
                self::assertNotNull($env['evict']);
                $evict = $env['evict'];
                $ledger->unwind($evict);
                $env['stale'][] = $evict;
                $env['evict'] = null;
                return;
        }

        self::fail("Unknown model action: {$action}");
    }

    /**
     * @param array{
     *     actor1: KeyLedgerTestActor,
     *     actor2: KeyLedgerTestActor,
     *     activation: ?ActivationTicket,
     *     openTurns: array<int, TurnTicket>,
     *     rollback: ?NestedRollbackTicket,
     *     settle: ?SettleTicket,
     *     evict: ?EvictTicket,
     *     stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|EvictTicket>,
     * } $env
     * @return list<string>
     */
    private function availableActions(KeyLedger $ledger, string $key, array $env, int $maxTurns): array
    {
        $slot = $ledger->slot($key);
        $actions = [];

        if ($slot === null) {
            return ['admitTurn', 'beginDeactivateInstanceUnheld'];
        }

        if ($slot instanceof Activating) {
            if ($slot->actor() === null) {
                $actions[] = 'bindInstance';
            }
            if ($slot->actor() !== null) {
                $actions[] = 'succeedActivation';
            }
            $actions[] = 'beginDeactivateInstanceUnheld';
            $actions[] = 'unwindActivation';

            return $actions;
        }

        if ($slot instanceof Active) {
            if (count($slot->openTurns) < $maxTurns) {
                $actions[] = 'admitTurn';
                $actions[] = 'beginDeactivateInstanceHeld';
            }
            $actions[] = 'beginDeactivateInstanceUnheld';
            if (!$slot->isIdle()) {
                if (!$slot->hookCalled) {
                    $actions[] = 'claimDeactivationHook';
                }
                $actions[] = 'leaveTurnReturned';
                $actions[] = 'leaveTurnThrew';
                $actions[] = 'unwindTurn';
            }

            return $actions;
        }

        if ($slot instanceof RollingBackNested) {
            if ($slot->active->openTurns !== []) {
                $actions[] = 'leaveTurnReturned';
                $actions[] = 'leaveTurnThrew';
                $actions[] = 'unwindTurn';
            }
            $actions[] = 'finishNestedRollbackOk';
            $actions[] = 'finishNestedRollbackFail';
            $actions[] = 'unwindNestedRollback';

            return $actions;
        }

        if ($slot instanceof Settling) {
            return ['finishSettle', 'unwindSettle'];
        }

        return ['unwindEvict'];
    }

    /**
     * @param array{
     *     actor1: KeyLedgerTestActor,
     *     actor2: KeyLedgerTestActor,
     *     activation: ?ActivationTicket,
     *     openTurns: array<int, TurnTicket>,
     *     rollback: ?NestedRollbackTicket,
     *     settle: ?SettleTicket,
     *     evict: ?EvictTicket,
     *     stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|EvictTicket>,
     * } $env
     */
    private function assertInvariants(KeyLedger $ledger, string $key, ActorReference $ref, array $env): void
    {
        $slot = $ledger->slot($key);

        self::assertSame($slot === null ? 0 : 1, $this->slotCount($ledger));

        $heldActor = $slot instanceof Evicting ? null : $slot?->actor();
        $isHeld = $slot instanceof Evicting || $heldActor !== null;
        self::assertSame($isHeld ? 1 : 0, $this->holderCount($ledger));
        if ($heldActor === null) {
            self::assertNull($ledger->holderOf($env['actor1']));
            self::assertSame(
                $slot instanceof Evicting ? $env['evict'] : null,
                $ledger->holderOf($env['actor2']),
            );
        } else {
            self::assertSame($key, $ledger->holderOf($heldActor)?->key);
            $other = $heldActor === $env['actor1'] ? $env['actor2'] : $env['actor1'];
            self::assertNull($ledger->holderOf($other));
        }

        if ($slot instanceof Active || $slot instanceof RollingBackNested) {
            $active = $slot instanceof Active ? $slot : $slot->active;
            self::assertSameSize($env['openTurns'], $active->openTurns);
            foreach ($env['openTurns'] as $turnId => $ticket) {
                self::assertArrayHasKey($turnId, $active->openTurns);
                self::assertTrue($slot->isHeldBy($ticket));
            }
        } else {
            self::assertSame([], $env['openTurns']);
        }

        if ($slot !== null && !$slot instanceof Active) {
            $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
            if ($heldActor !== null) {
                $this->assertBusy(
                    static fn() => $ledger->beginDeactivateInstance($heldActor, new ActorReference('x', 'Other')),
                    $ref,
                );
            }
            if ($slot instanceof Evicting) {
                $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($env['actor2'], $ref), $ref);
            }
            if ($slot instanceof RollingBackNested || $slot instanceof Settling) {
                $collision = $ledger->beginDeactivateInstance($env['actor2'], $ref);
                self::assertInstanceOf(UnheldLiveCollision::class, $collision);
                $ledger->unwind($collision);
            }
            self::assertSame($slot, $ledger->slot($key));
        }

        self::assertSame($isHeld ? 1 : 0, $this->holderCount($ledger), 'Refused calls must not reserve an instance');
    }

    /**
     * @param array{
     *     actor1: KeyLedgerTestActor,
     *     actor2: KeyLedgerTestActor,
     *     activation: ?ActivationTicket,
     *     openTurns: array<int, TurnTicket>,
     *     rollback: ?NestedRollbackTicket,
     *     settle: ?SettleTicket,
     *     evict: ?EvictTicket,
     *     stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|EvictTicket>,
     * } $env
     */
    private function assertStaleTicketsDoNotMutate(KeyLedger $ledger, string $key, array $env, ActorStates $states): void
    {
        $recent = array_slice($env['stale'], -3);
        $slotBefore = $ledger->slot($key);
        $heldBefore = $this->holderCount($ledger);

        foreach ($recent as $ticket) {
            if ($ticket instanceof ActivationTicket) {
                $this->assertIllegal(static fn() => $ledger->succeedActivation($ticket, $env['actor1'], $states));
                $this->assertIllegal(static fn() => $ledger->bindInstance($ticket, $env['actor2']));
                $ledger->unwind($ticket);
            } elseif ($ticket instanceof TurnTicket) {
                $this->assertIllegal(static fn() => $ledger->leaveTurn($ticket, TurnExit::Returned));
                $this->assertIllegal(static fn() => $ledger->claimDeactivationHook($ticket));
                $ledger->unwind($ticket);
            } elseif ($ticket instanceof NestedRollbackTicket) {
                $this->assertIllegal(static fn() => $ledger->finishNestedRollback($ticket, true));
                $ledger->unwind($ticket);
            } elseif ($ticket instanceof SettleTicket) {
                $this->assertIllegal(static fn() => $ledger->finishSettle($ticket));
                $ledger->unwind($ticket);
            } else {
                $ledger->unwind($ticket);
            }

            self::assertSame($slotBefore, $ledger->slot($key));
            self::assertSame($heldBefore, $this->holderCount($ledger));
        }
    }

    /**
     * @param list<string> $trace
     */
    private function assertCanReachQuiescence(array $trace, ActorReference $ref, ActorStates $states): void
    {
        [$ledger, $env] = $this->replayTrace($trace, $ref, $states);
        $key = KeyLedger::keyOf($ref);

        if ($env['activation'] !== null) {
            $ledger->unwind($env['activation']);
        }
        foreach ($env['openTurns'] as $turn) {
            $ledger->unwind($turn);
        }
        if ($env['rollback'] !== null) {
            $ledger->unwind($env['rollback']);
        }
        if ($env['settle'] !== null) {
            $ledger->unwind($env['settle']);
        }
        if ($env['evict'] !== null) {
            $ledger->unwind($env['evict']);
        }

        $slot = $ledger->slot($key);
        self::assertTrue(
            $slot === null || $slot instanceof Active && $slot->isIdle(),
            'Every reachable state must be able to reach Vacant or idle Active(turns: 0)',
        );
    }

    /**
     * @param array<int, TurnTicket> $openTurns
     */
    private function stateSignature(KeyLedger $ledger, string $key, array $openTurns): string
    {
        $slot = $ledger->slot($key);
        if ($slot === null) {
            return 'Vacant';
        }

        if ($slot instanceof Activating) {
            return 'Activating:act=' . (int) ($slot->actor() !== null);
        }

        if ($slot instanceof Active) {
            return sprintf(
                'Active:t=%d:r=%d:h=%d:ot=%d',
                count($slot->openTurns),
                $slot->retention->value,
                (int) $slot->hookCalled,
                count($openTurns),
            );
        }

        if ($slot instanceof RollingBackNested) {
            return sprintf(
                'RollingBackNested:t=%d:r=%d:h=%d:ot=%d',
                count($slot->active->openTurns),
                $slot->active->retention->value,
                (int) $slot->active->hookCalled,
                count($openTurns),
            );
        }

        if ($slot instanceof Settling) {
            return 'Settling:r=' . $slot->active->retention->value;
        }

        return 'Evicting';
    }
}
