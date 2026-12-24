<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use DateTimeImmutable;

/**
 * The time in a workflow test, with the events that become due as it advances.
 *
 * @internal
 */
final class TestClock
{
    /** @var list<array{at: DateTimeImmutable, workflow: TestedWorkflow, generation: int, event: array<string, mixed>}> */
    private array $due = [];

    public function __construct(
        public private(set) DateTimeImmutable $now,
    ) {}

    /**
     * @param array<string, mixed> $event
     */
    public function schedule(DateTimeImmutable $at, TestedWorkflow $workflow, array $event): void
    {
        $this->due[] = ['at' => $at, 'workflow' => $workflow, 'generation' => $workflow->generation, 'event' => $event];
        usort($this->due, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);
    }

    /**
     * Moves on to the next event and delivers it, unless none is due until `$limit`.
     */
    public function deliverNext(?DateTimeImmutable $limit = null): bool
    {
        $this->due = array_values(array_filter(
            $this->due,
            static fn(array $due): bool => (
                !$due['workflow']->status->isTerminal()
                && $due['generation'] === $due['workflow']->generation
            ),
        ));
        $next = $this->due[0] ?? null;
        if ($next === null || $limit !== null && $next['at'] > $limit) {
            return false;
        }
        array_shift($this->due);
        $this->now = max($this->now, $next['at']);
        $next['workflow']->inbox[] = $next['event'];

        return true;
    }

    /**
     * Withdraws the events that are not due yet, such as the start of a workflow.
     *
     * @return list<array<string, mixed>>
     */
    public function withdraw(TestedWorkflow $workflow): array
    {
        $isOwn = static fn(array $due): bool => $due['workflow'] === $workflow;
        $own = array_filter($this->due, $isOwn);
        $this->due = array_values(array_diff_key($this->due, $own));

        return array_values(array_column($own, 'event'));
    }

    public function moveTo(DateTimeImmutable $time): void
    {
        $this->now = $time;
    }

    /**
     * @return array{seconds: int, nanos: int} a protobuf `Timestamp`
     */
    public function timestamp(): array
    {
        return self::toTimestamp($this->now);
    }

    /**
     * @return array{seconds: int, nanos: int}
     */
    public static function toTimestamp(DateTimeImmutable $time): array
    {
        return ['seconds' => $time->getTimestamp(), 'nanos' => (int) $time->format('u') * 1000];
    }

    /**
     * @param array{seconds: int, nanos: int} $timestamp
     */
    public static function fromTimestamp(array $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $timestamp['seconds'])->modify(
            '+' . intdiv($timestamp['nanos'], 1000) . ' microseconds',
        );
    }
}
