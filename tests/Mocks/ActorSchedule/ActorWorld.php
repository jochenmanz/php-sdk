<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Dapr\Actors\ActorReference;
use PHPUnit\Framework\Assert;

final class ActorWorld
{
    private int $sequence = 0;

    private int $nextTurnId = 0;

    /** @var array<string, array<string, mixed>> */
    private array $sidecarState = [];

    /** @var array<string, int> */
    private array $generations = [];

    /**
     * @var array<int, array{
     *     id: int,
     *     fiber: string,
     *     key: string,
     *     status: TurnOutcome,
     *     generation: ?int,
     *     writes: array<string, array{value: mixed, seq: int}>,
     *     startedAtSeq: int,
     *     endedAtSeq: ?int,
     * }>
     */
    private array $turns = [];

    /** @var array<string, list<int>> */
    private array $fiberTurnStack = [];

    /**
     * @var list<array{
     *     seq: int,
     *     key: string,
     *     operations: list<array<string, mixed>>,
     *     upserts: array<string, mixed>,
     *     deletes: list<string>,
     *     succeeded: bool,
     *     fiber: string,
     * }>
     */
    private array $commits = [];

    /** @var list<array{seq: int, hook: string, key: string, generation: int, fiber: string}> */
    private array $hooks = [];

    /** @var list<array{seq: int, level: string, message: string, context: array<string, mixed>, fiber: string}> */
    private array $logs = [];

    /** @var list<array{seq: int, method: string, path: string, fiber: string}> */
    private array $sidecarRequests = [];

    /** @var list<array{seq: int, op: string, key: string, fiber: string}> */
    private array $stateWrites = [];

    /** @var list<string> */
    private array $refusalViolations = [];

    public static function keyOf(ActorReference $reference): string
    {
        return self::keyFor($reference->actorType, $reference->id);
    }

    public static function keyFor(string $actorType, string $actorId): string
    {
        return "{$actorType}/{$actorId}";
    }

    public function nextSequence(): int
    {
        return ++$this->sequence;
    }

    public function seedSidecarState(ActorReference $reference, string $property, mixed $value): void
    {
        $this->sidecarState[self::keyOf($reference)][$property] = $value;
    }

    public function beginActivationConstruction(string $key): int
    {
        $generation = ($this->generations[$key] ?? 0) + 1;
        $this->generations[$key] = $generation;

        return $generation;
    }

    public function latestGeneration(string $key): int
    {
        return $this->generations[$key] ?? 0;
    }

    public function beginTurn(string $key, string $fiber): int
    {
        $id = ++$this->nextTurnId;
        $seq = $this->nextSequence();
        $this->turns[$id] = [
            'id' => $id,
            'fiber' => $fiber,
            'key' => $key,
            'status' => TurnOutcome::Running,
            'generation' => null,
            'writes' => [],
            'startedAtSeq' => $seq,
            'endedAtSeq' => null,
        ];
        $this->fiberTurnStack[$fiber][] = $id;

        return $id;
    }

    public function bindTurnGeneration(int $turnId, int $generation): void
    {
        if (!isset($this->turns[$turnId])) {
            return;
        }
        $this->turns[$turnId]['generation'] = $generation;
    }

    public function endTurn(int $turnId, TurnOutcome $outcome): void
    {
        if (!isset($this->turns[$turnId])) {
            return;
        }
        $fiber = $this->turns[$turnId]['fiber'];
        $this->turns[$turnId]['status'] = $outcome;
        $this->turns[$turnId]['endedAtSeq'] = $this->nextSequence();

        $stack = $this->fiberTurnStack[$fiber] ?? [];
        $pos = array_search($turnId, $stack, true);
        if ($pos !== false) {
            array_splice($stack, (int) $pos, 1);
            $this->fiberTurnStack[$fiber] = $stack;
        }
    }

    public function activeTurnId(string $fiber): ?int
    {
        $stack = $this->fiberTurnStack[$fiber] ?? [];

        return $stack === [] ? null : $stack[array_key_last($stack)];
    }

    public function markFiberUnwound(string $fiber): void
    {
        foreach ($this->fiberTurnStack[$fiber] ?? [] as $turnId) {
            if (($this->turns[$turnId]['status'] ?? null) === TurnOutcome::Running) {
                $this->turns[$turnId]['status'] = TurnOutcome::Abandoned;
                $this->turns[$turnId]['endedAtSeq'] = $this->nextSequence();
            }
        }
        $this->fiberTurnStack[$fiber] = [];
    }

    public function recordStateWrite(string $key, string $property, mixed $value, string $fiber): ?int
    {
        $seq = $this->nextSequence();
        $this->stateWrites[] = ['seq' => $seq, 'op' => $property, 'key' => $key, 'fiber' => $fiber];

        $turnId = $this->activeTurnId($fiber);
        if ($turnId !== null && isset($this->turns[$turnId])) {
            $this->turns[$turnId]['writes'][$property] = ['value' => $value, 'seq' => $seq];
        }

        return $turnId;
    }

    /** @return array{found: bool, value: mixed} */
    public function readSidecarState(string $key, string $property): array
    {
        $bucket = $this->sidecarState[$key] ?? [];
        if (!array_key_exists($property, $bucket)) {
            return ['found' => false, 'value' => null];
        }

        return ['found' => true, 'value' => $bucket[$property]];
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    public function applySidecarCommit(string $key, array $operations, bool $succeeded, string $fiber): int
    {
        $seq = $this->nextSequence();
        $upserts = [];
        $deletes = [];

        foreach ($operations as $operation) {
            $op = $operation['operation'] ?? null;
            $req = is_array($operation['request'] ?? null) ? $operation['request'] : [];
            $prop = is_string($req['key'] ?? null) ? $req['key'] : null;
            if ($prop === null) {
                continue;
            }
            if ($op === 'upsert') {
                $upserts[$prop] = $req['value'] ?? null;
                if ($succeeded) {
                    $this->sidecarState[$key][$prop] = $req['value'] ?? null;
                }
            } elseif ($op === 'delete') {
                $deletes[] = $prop;
                if ($succeeded) {
                    unset($this->sidecarState[$key][$prop]);
                }
            }
        }

        $this->commits[] = [
            'seq' => $seq,
            'key' => $key,
            'operations' => $operations,
            'upserts' => $upserts,
            'deletes' => $deletes,
            'succeeded' => $succeeded,
            'fiber' => $fiber,
        ];

        return $seq;
    }

    public function recordSidecarRequest(string $method, string $path, string $fiber): void
    {
        $this->sidecarRequests[] = [
            'seq' => $this->nextSequence(),
            'method' => $method,
            'path' => $path,
            'fiber' => $fiber,
        ];
    }

    public function recordHook(string $hook, string $key, int $generation, string $fiber): void
    {
        $this->hooks[] = [
            'seq' => $this->nextSequence(),
            'hook' => $hook,
            'key' => $key,
            'generation' => $generation,
            'fiber' => $fiber,
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function recordLog(string $level, string $message, array $context, string $fiber): void
    {
        $this->logs[] = [
            'seq' => $this->nextSequence(),
            'level' => $level,
            'message' => $message,
            'context' => $context,
            'fiber' => $fiber,
        ];
    }

    /** @return array{requests: int, hooks: int, stateWrites: int} */
    public function snapshotFiberEffects(string $fiber): array
    {
        return [
            'requests' => count(array_filter(
                $this->sidecarRequests,
                static fn(array $r): bool => $r['fiber'] === $fiber,
            )),
            'hooks' => count(array_filter($this->hooks, static fn(array $h): bool => $h['fiber'] === $fiber)),
            'stateWrites' => count(array_filter(
                $this->stateWrites,
                static fn(array $m): bool => $m['fiber'] === $fiber,
            )),
        ];
    }

    /**
     * @param array{requests: int, hooks: int, stateWrites: int} $before
     */
    public function verifyRefusalPurityFor(string $fiber, string $operation, array $before): void
    {
        $after = $this->snapshotFiberEffects($fiber);
        $deltas = [];
        if ($after['requests'] !== $before['requests']) {
            $deltas[] = 'sidecar requests +' . ($after['requests'] - $before['requests']);
        }
        if ($after['hooks'] !== $before['hooks']) {
            $deltas[] = 'hooks +' . ($after['hooks'] - $before['hooks']);
        }
        if ($after['stateWrites'] !== $before['stateWrites']) {
            $deltas[] = 'state writes +' . ($after['stateWrites'] - $before['stateWrites']);
        }
        if ($deltas !== []) {
            $this->refusalViolations[] = sprintf(
                "Refusal purity violated on %s (fiber '%s'): ActorBusy still performed %s",
                $operation,
                $fiber,
                implode(', ', $deltas),
            );
        }
    }

    public function assertNoLostWrites(): void
    {
        $violations = [];

        foreach ($this->turns as $turn) {
            if ($turn['status'] !== TurnOutcome::Succeeded) {
                continue;
            }

            foreach ($turn['writes'] as $property => $write) {
                $committed = $this->hasSucceededCommit($turn['key'], $property, $write['value'], $write['seq']);
                if ($committed) {
                    continue;
                }

                if ($this->wasSupersededByLaterCommittedSucceededTurn($turn['key'], $property, $write['seq'])) {
                    continue;
                }

                $violations[] = sprintf(
                    "Lost write for succeeded turn #%d (fiber '%s') on '%s': property '%s' = %s (write seq #%d) was never included in a succeeded sidecar commit",
                    $turn['id'],
                    $turn['fiber'],
                    $turn['key'],
                    $property,
                    json_encode($write['value']),
                    $write['seq'],
                );
            }
        }

        if ($violations !== []) {
            Assert::fail("NoLostWrite invariant failed:\n- " . implode("\n- ", $violations));
        }
    }

    public function assertRefusalPurity(): void
    {
        if ($this->refusalViolations !== []) {
            Assert::fail("RefusalPurity invariant failed:\n- " . implode("\n- ", $this->refusalViolations));
        }
    }

    /** @return array<string, mixed> */
    public function sidecarState(string $key): array
    {
        return $this->sidecarState[$key] ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function commits(?string $key = null): array
    {
        if ($key === null) {
            return $this->commits;
        }

        return array_values(array_filter($this->commits, static fn(array $c): bool => $c['key'] === $key));
    }

    /** @return list<array<string, mixed>> */
    public function hooks(?string $hook = null): array
    {
        if ($hook === null) {
            return $this->hooks;
        }

        return array_values(array_filter($this->hooks, static fn(array $h): bool => $h['hook'] === $hook));
    }

    /** @return list<array<string, mixed>> */
    public function logs(): array
    {
        return $this->logs;
    }

    /** @return array<int, array<string, mixed>> */
    public function turns(): array
    {
        return $this->turns;
    }

    private function hasSucceededCommit(string $key, string $property, mixed $value, int $afterSeq): bool
    {
        foreach ($this->commits as $commit) {
            if (
                $commit['succeeded']
                && $commit['key'] === $key
                && $commit['seq'] > $afterSeq
                && array_key_exists($property, $commit['upserts'])
                && $commit['upserts'][$property] === $value
            ) {
                return true;
            }
        }

        return false;
    }

    private function wasSupersededByLaterCommittedSucceededTurn(string $key, string $property, int $writeSeq): bool
    {
        foreach ($this->turns as $other) {
            if ($other['status'] !== TurnOutcome::Succeeded || $other['key'] !== $key) {
                continue;
            }
            $otherWrite = $other['writes'][$property] ?? null;
            if ($otherWrite === null || $otherWrite['seq'] <= $writeSeq) {
                continue;
            }
            if ($this->hasSucceededCommit($key, $property, $otherWrite['value'], $otherWrite['seq'])) {
                return true;
            }
        }

        return false;
    }
}
