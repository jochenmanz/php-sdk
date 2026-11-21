<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Dapr\Actors\ActorReference;
use PHPUnit\Framework\Assert;

enum TurnOutcome: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Refused = 'refused';
    case Failed = 'failed';
    case Abandoned = 'abandoned';
}

/**
 * Deterministic in-memory ground truth for an actor schedule run: tracks sidecar state,
 * persisted cache generations, turns, commits, resets, clearings, hooks, and property checks.
 */
final class ActorWorld
{
    private int $sequence = 0;

    private int $nextTurnId = 0;

    /** @var array<string, array<string, mixed>> key => [property => value] */
    private array $sidecarState = [];

    /** @var array<string, array<string, array{data: array<string, mixed>, generation: int}>> key => stateName => bucket */
    private array $persistedCache = [];

    /** @var array<string, int> key => highest allocated generation */
    private array $generations = [];

    /** @var array<string, int> key => generation currently being constructed */
    private array $constructingGeneration = [];

    /** @var array<string, int> key => wave id for unheld clearings */
    private array $unheldWaves = [];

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

    /** @var array<string, list<int>> fiber => stack of active turn ids */
    private array $fiberTurnStack = [];

    /** @var array<string, array<string, int>> fiber => key => generation */
    private array $fiberTurnGeneration = [];

    /** @var array<string, array<string, int>> fiber => key => generation being deactivated */
    private array $fiberDeactivationGeneration = [];

    private int $nextDeactivationId = 0;

    /** @var array<int, array{id: int, fiber: string, key: string, generation: int, startedAtSeq: int, endedAtSeq: ?int}> */
    private array $deactivations = [];

    /** @var array<string, list<int>> fiber => stack of active deactivation ids */
    private array $fiberDeactivationStack = [];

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

    /**
     * @var list<array{
     *     seq: int,
     *     key: string,
     *     property: string,
     *     value: mixed,
     *     writerTurnId: int,
     *     writerFiber: string,
     *     resetFiber: string,
     * }>
     */
    private array $wipedWrites = [];

    /**
     * @var list<array{
     *     seq: int,
     *     key: string,
     *     type: string,
     *     id: string,
     *     generation: int,
     *     wave: int,
     *     fiber: string,
     *     clearedGenerations: list<int>,
     *     succeeded: bool,
     * }>
     */
    private array $cacheClears = [];

    /** @var list<string> */
    private array $replacementViolations = [];

    /** @var list<array{seq: int, hook: string, key: string, generation: int, fiber: string}> */
    private array $hooks = [];

    /** @var list<array{seq: int, level: string, message: string, context: array<string, mixed>, fiber: string}> */
    private array $logs = [];

    /** @var list<array{seq: int, method: string, path: string, fiber: string}> */
    private array $sidecarRequests = [];

    /** @var list<array{seq: int, op: string, key: string, fiber: string}> */
    private array $cacheMutations = [];

    /** @var list<string> */
    private array $refusalViolations = [];

    public static function keyOf(ActorReference $reference): string
    {
        return self::keyFor($reference->getActorType(), $reference->getActorId());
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

    /**
     * @param array<string, mixed> $data
     */
    public function seedPersistedCache(
        ActorReference $reference,
        string $stateName,
        array $data,
        int $generation = 0,
    ): void {
        $this->persistedCache[self::keyOf($reference)][$stateName] = [
            'data' => $data,
            'generation' => $generation,
        ];
    }

    public function beginActivationConstruction(string $key): int
    {
        $generation = ($this->generations[$key] ?? 0) + 1;
        $this->generations[$key] = $generation;
        $this->constructingGeneration[$key] = $generation;
        $this->unheldWaves[$key] = ($this->unheldWaves[$key] ?? 0) + 1;

        return $generation;
    }

    public function currentConstructingGeneration(string $key): int
    {
        return $this->constructingGeneration[$key] ?? $this->generations[$key] ?? 0;
    }

    public function latestGeneration(string $key): int
    {
        return $this->generations[$key] ?? 0;
    }

    /** @return array<string, mixed> */
    public function readPersistedCache(string $key, string $stateName): array
    {
        return $this->persistedCache[$key][$stateName]['data'] ?? [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function writePersistedCache(
        string $key,
        string $stateName,
        array $data,
        int $generation,
        string $fiber,
    ): void {
        $seq = $this->nextSequence();
        $this->cacheMutations[] = ['seq' => $seq, 'op' => 'flush', 'key' => $key, 'fiber' => $fiber];

        if ($data === []) {
            unset($this->persistedCache[$key][$stateName]);
            if (($this->persistedCache[$key] ?? []) === []) {
                unset($this->persistedCache[$key]);
            }

            return;
        }

        $this->persistedCache[$key][$stateName] = [
            'data' => $data,
            'generation' => $generation,
        ];
    }

    public function clearPersistedCache(string $type, string $id, string $fiber): void
    {
        $key = self::keyFor($type, $id);
        $seq = $this->nextSequence();
        $this->cacheMutations[] = ['seq' => $seq, 'op' => 'clearActor', 'key' => $key, 'fiber' => $fiber];

        $clearingGen = $this->inferClearingGeneration($key, $fiber);
        $wave = $this->unheldWaves[$key] ?? 0;

        $clearedGenerations = [];
        foreach ($this->persistedCache[$key] ?? [] as $stateName => $bucket) {
            $entryGen = $bucket['generation'];
            $clearedGenerations[] = $entryGen;
            if ($entryGen > $clearingGen && $bucket['data'] !== []) {
                $this->replacementViolations[] = sprintf(
                    "Replacement integrity violated on '%s': clearing by generation %d (fiber '%s') deleted cache state '%s' written by newer generation %d",
                    $key,
                    $clearingGen,
                    $fiber,
                    $stateName,
                    $entryGen,
                );
            }
        }

        $this->cacheClears[] = [
            'seq' => $seq,
            'key' => $key,
            'type' => $type,
            'id' => $id,
            'generation' => $clearingGen,
            'wave' => $wave,
            'fiber' => $fiber,
            'opId' => $this->activeOperationId($fiber),
            'opStartSeq' => $this->activeOperationStartSeq($fiber, $seq),
            'clearedGenerations' => array_values(array_unique($clearedGenerations)),
            'succeeded' => true,
        ];

        unset($this->persistedCache[$key]);
    }

    public function recordFailedCacheClear(string $type, string $id, string $fiber): void
    {
        $key = self::keyFor($type, $id);
        $seq = $this->nextSequence();
        $this->cacheClears[] = [
            'seq' => $seq,
            'key' => $key,
            'type' => $type,
            'id' => $id,
            'generation' => $this->inferClearingGeneration($key, $fiber),
            'wave' => $this->unheldWaves[$key] ?? 0,
            'fiber' => $fiber,
            'opId' => $this->activeOperationId($fiber),
            'opStartSeq' => $this->activeOperationStartSeq($fiber, $seq),
            'clearedGenerations' => [],
            'succeeded' => false,
        ];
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
        $fiber = $this->turns[$turnId]['fiber'];
        $key = $this->turns[$turnId]['key'];
        $this->fiberTurnGeneration[$fiber][$key] = $generation;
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
        $this->cacheMutations[] = ['seq' => $seq, 'op' => "set:{$property}", 'key' => $key, 'fiber' => $fiber];

        $turnId = $this->activeTurnId($fiber);
        if ($turnId !== null && isset($this->turns[$turnId])) {
            $this->turns[$turnId]['writes'][$property] = ['value' => $value, 'seq' => $seq];
        }

        return $turnId;
    }

    public function recordCacheEvict(string $key, string $property, string $fiber): void
    {
        $seq = $this->nextSequence();
        $this->cacheMutations[] = ['seq' => $seq, 'op' => "evict:{$property}", 'key' => $key, 'fiber' => $fiber];
    }

    /**
     * @param array<string, array{value: mixed, writerTurnId: ?int, writerFiber: ?string}> $entriesBeforeReset
     */
    public function recordCacheReset(string $key, array $entriesBeforeReset, string $fiber): void
    {
        $seq = $this->nextSequence();
        $this->cacheMutations[] = ['seq' => $seq, 'op' => 'reset', 'key' => $key, 'fiber' => $fiber];

        foreach ($entriesBeforeReset as $property => $meta) {
            $writerTurnId = $meta['writerTurnId'];
            $writerFiber = $meta['writerFiber'];
            if ($writerTurnId !== null && $writerFiber !== null && $writerFiber !== $fiber) {
                $this->wipedWrites[] = [
                    'seq' => $seq,
                    'key' => $key,
                    'property' => $property,
                    'value' => $meta['value'],
                    'writerTurnId' => $writerTurnId,
                    'writerFiber' => $writerFiber,
                    'resetFiber' => $fiber,
                ];
            }
        }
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
        if ($hook === 'onDeactivation') {
            $this->fiberDeactivationGeneration[$fiber][$key] = $generation;
        }
    }

    public function beginDeactivation(string $key, int $generation, string $fiber): int
    {
        $id = ++$this->nextDeactivationId;
        $this->deactivations[$id] = [
            'id' => $id,
            'fiber' => $fiber,
            'key' => $key,
            'generation' => $generation,
            'startedAtSeq' => $this->nextSequence(),
            'endedAtSeq' => null,
        ];
        $this->fiberDeactivationStack[$fiber][] = $id;
        $this->fiberDeactivationGeneration[$fiber][$key] = $generation;

        return $id;
    }

    public function endDeactivation(int $deactivationId): void
    {
        if (!isset($this->deactivations[$deactivationId])) {
            return;
        }
        $fiber = $this->deactivations[$deactivationId]['fiber'];
        $key = $this->deactivations[$deactivationId]['key'];
        $this->deactivations[$deactivationId]['endedAtSeq'] = $this->nextSequence();

        $stack = $this->fiberDeactivationStack[$fiber] ?? [];
        $pos = array_search($deactivationId, $stack, true);
        if ($pos !== false) {
            array_splice($stack, (int) $pos, 1);
            $this->fiberDeactivationStack[$fiber] = $stack;
        }
        unset($this->fiberDeactivationGeneration[$fiber][$key]);
    }

    public function noteDeactivationTarget(string $key, int $generation, string $fiber): void
    {
        $this->fiberDeactivationGeneration[$fiber][$key] = $generation;
    }

    public function clearDeactivationTarget(string $key, string $fiber): void
    {
        unset($this->fiberDeactivationGeneration[$fiber][$key]);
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

    /** @return array{requests: int, hooks: int, cacheMutations: int} */
    public function snapshotFiberEffects(string $fiber): array
    {
        return [
            'requests' => count(array_filter(
                $this->sidecarRequests,
                static fn(array $r): bool => $r['fiber'] === $fiber,
            )),
            'hooks' => count(array_filter($this->hooks, static fn(array $h): bool => $h['fiber'] === $fiber)),
            'cacheMutations' => count(array_filter(
                $this->cacheMutations,
                static fn(array $m): bool => $m['fiber'] === $fiber,
            )),
        ];
    }

    /**
     * @param array{requests: int, hooks: int, cacheMutations: int} $before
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
        if ($after['cacheMutations'] !== $before['cacheMutations']) {
            $deltas[] = 'cache mutations +' . ($after['cacheMutations'] - $before['cacheMutations']);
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

    /**
     * Property P1 (No lost writes): every turn that returned success had each of its state writes
     * included in a succeeded sidecar commit (unless superseded by a later committed write from another
     * succeeded turn) and not silently wiped by a concurrent reset/commit.
     */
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

                $wipeNote = $this->describeWipeFor($turn['id'], $property);
                $violations[] = sprintf(
                    "Lost write for succeeded turn #%d (fiber '%s') on '%s': property '%s' = %s (write seq #%d) was never included in a succeeded sidecar commit%s",
                    $turn['id'],
                    $turn['fiber'],
                    $turn['key'],
                    $property,
                    json_encode($write['value']),
                    $write['seq'],
                    $wipeNote,
                );
            }
        }

        if ($violations !== []) {
            Assert::fail("NoLostWrite invariant failed:\n- " . implode("\n- ", $violations));
        }
    }

    /**
     * Property P2 (Single cache clearing): each deactivated generation clears its cache at most once,
     * and overlapping deactivations (held or unheld in the same wave) never clear the same key twice.
     */
    public function assertSingleClearing(?string $key = null): void
    {
        $clears = $this->cacheClears($key);
        /** @var array<string, list<array<string, mixed>>> $groups */
        $groups = [];

        foreach ($clears as $clear) {
            $bucket = $clear['generation'] > 0
                ? "{$clear['key']}@gen{$clear['generation']}"
                : "{$clear['key']}@unheld-wave{$clear['wave']}";
            $groups[$bucket][] = $clear;
        }

        $violations = [];
        foreach ($groups as $bucket => $records) {
            $count = count($records);
            for ($i = 0; $i < $count; ++$i) {
                $first = $records[$i];
                $firstEndSeq = $this->operationEndSeq($first['opId'] ?? null, $first['seq']);
                for ($j = $i + 1; $j < $count; ++$j) {
                    $second = $records[$j];
                    // Overlapping operations (or repeated clears inside one operation) on the same generation/wave
                    // must never perform more than one cache clearing.
                    if ($second['opStartSeq'] < $firstEndSeq) {
                        $violations[] = sprintf(
                            "Duplicate cache clearing for '%s': overlapping operations both cleared (%s#%d and %s#%d)",
                            $bucket,
                            $first['fiber'],
                            $first['seq'],
                            $second['fiber'],
                            $second['seq'],
                        );
                    }
                }
            }
        }

        if ($violations !== []) {
            Assert::fail("OneClearing invariant failed:\n- " . implode("\n- ", $violations));
        }
    }

    /**
     * Property P3 (Replacement integrity): no late clearing from an earlier generation or unheld
     * deactivation removes cache entries written by a replacement activation.
     */
    public function assertReplacementIntegrity(?string $key = null): void
    {
        $violations = $key === null
            ? $this->replacementViolations
            : array_values(array_filter($this->replacementViolations, static fn(string $v): bool => str_contains(
                $v,
                "'{$key}'",
            )));

        if ($violations !== []) {
            Assert::fail("ReplacementIntegrity invariant failed:\n- " . implode("\n- ", $violations));
        }
    }

    /**
     * Property P4 (Refusal purity): an ActorBusy refusal sent no sidecar request, ran no hook,
     * and performed no cache mutation.
     */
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

    /** @return array<string, array{data: array<string, mixed>, generation: int}> */
    public function persistedCache(string $key): array
    {
        return $this->persistedCache[$key] ?? [];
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
    public function cacheClears(?string $key = null): array
    {
        if ($key === null) {
            return $this->cacheClears;
        }

        return array_values(array_filter($this->cacheClears, static fn(array $c): bool => $c['key'] === $key));
    }

    /** @return list<array<string, mixed>> */
    public function wipedWrites(): array
    {
        return $this->wipedWrites;
    }

    /** @return list<string> */
    public function replacementViolations(): array
    {
        return $this->replacementViolations;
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

    private function activeOperationId(string $fiber): ?string
    {
        $deactStack = $this->fiberDeactivationStack[$fiber] ?? [];
        if ($deactStack !== []) {
            return 'deact:' . $deactStack[array_key_last($deactStack)];
        }

        $turnId = $this->activeTurnId($fiber);

        return $turnId !== null ? 'turn:' . $turnId : null;
    }

    private function activeOperationStartSeq(string $fiber, int $fallbackSeq): int
    {
        $deactStack = $this->fiberDeactivationStack[$fiber] ?? [];
        if ($deactStack !== []) {
            $id = $deactStack[array_key_last($deactStack)];

            return $this->deactivations[$id]['startedAtSeq'] ?? $fallbackSeq;
        }

        $turnId = $this->activeTurnId($fiber);
        if ($turnId !== null) {
            return $this->turns[$turnId]['startedAtSeq'] ?? $fallbackSeq;
        }

        return $fallbackSeq;
    }

    private function operationEndSeq(?string $opId, int $fallbackSeq): int
    {
        if ($opId === null) {
            return $fallbackSeq;
        }

        if (str_starts_with($opId, 'deact:')) {
            $id = (int) substr($opId, 6);

            return $this->deactivations[$id]['endedAtSeq'] ?? PHP_INT_MAX;
        }

        if (str_starts_with($opId, 'turn:')) {
            $id = (int) substr($opId, 5);

            return $this->turns[$id]['endedAtSeq'] ?? PHP_INT_MAX;
        }

        return $fallbackSeq;
    }

    private function inferClearingGeneration(string $key, string $fiber): int
    {
        if (isset($this->fiberDeactivationGeneration[$fiber][$key])) {
            return $this->fiberDeactivationGeneration[$fiber][$key];
        }

        $turnId = $this->activeTurnId($fiber);
        if ($turnId !== null && ($this->turns[$turnId]['key'] ?? null) === $key) {
            $turnGeneration = $this->turns[$turnId]['generation'] ?? null;

            return $turnGeneration ?? (($this->generations[$key] ?? 0) + 1);
        }

        if (isset($this->fiberTurnGeneration[$fiber][$key])) {
            return $this->fiberTurnGeneration[$fiber][$key];
        }

        return 0;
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

    private function describeWipeFor(int $turnId, string $property): string
    {
        foreach ($this->wipedWrites as $wipe) {
            if ($wipe['writerTurnId'] === $turnId && $wipe['property'] === $property) {
                return sprintf(
                    " (wiped from cache by concurrent reset in fiber '%s' at seq #%d)",
                    $wipe['resetFiber'],
                    $wipe['seq'],
                );
            }
        }

        return '';
    }
}
