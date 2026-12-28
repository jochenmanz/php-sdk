<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Workflow\Internal\Worker\WorkflowActionMapper;
use Dapr\Workflow\Internal\Worker\WorkflowVersion;
use LogicException;

/**
 * Plays the sidecar for the workflow engine of the SDK: gives the workflows their turns, and keeps the histories.
 *
 * @internal
 */
final class WorkflowEngine
{
    /** Turns that one workflow may take before it has to end or continue as new. Each one replays the whole history. */
    private const int MOST_TURNS = 250;

    /** Turns that all workflows may take without waiting for a timer or an event. */
    private const int MOST_TURNS_AT_ONCE = 5_000;

    private bool $isRunning = false;

    public function __construct(
        private readonly TestedApp $app,
        private readonly TestedWorkflows $workflows,
        private readonly WorkflowActions $actions,
        private readonly TestClock $clock,
        private readonly int $mostTurns = self::MOST_TURNS,
        private readonly int $mostTurnsAtOnce = self::MOST_TURNS_AT_ONCE,
    ) {}

    /**
     * Runs all workflows until each one waits for a later timer or an event, or has ended.
     */
    public function run(): void
    {
        if ($this->isRunning) {
            return; // called by a fake: the loop that runs it goes on with the event
        }
        $this->isRunning = true;
        try {
            $this->runAll();
        } finally {
            $this->isRunning = false;
        }
    }

    private function runAll(): void
    {
        for ($turns = 0; $turns < $this->mostTurnsAtOnce; $turns++) {
            $ready = array_find(
                $this->workflows->all,
                static fn(TestedWorkflow $workflow): bool => $workflow->isReady(),
            );
            if ($ready === null && !$this->clock->deliverNext($this->clock->now)) {
                return;
            }
            if ($ready !== null) {
                $this->turn($ready);
            }
            $this->app->failedAssertion->rethrow();
        }
        throw new LogicException(
            'The workflows keep running without waiting for anything. Is one of them an endless loop?',
        );
    }

    private function turn(TestedWorkflow $workflow): void
    {
        $time = ['timestamp' => $this->clock->timestamp()];
        $events = array_map(static fn(array $event): array => $event + $time, $workflow->inbox);
        $workflow->inbox = [];
        if (++$workflow->turns > $this->mostTurns) {
            throw new LogicException(
                "Workflow '{$workflow->name}' took "
                . $this->mostTurns
                . ' turns. Is it an endless loop? A long-running '
                . 'workflow has to call continueAsNew() from time to time.',
            );
        }
        $turn = ['eventId' => -1, ...$time, 'workflowStarted' => []];
        /** @var array{
         *     actions: list<array<string, mixed>>,
         *     customStatus?: array{value: string},
         *     version?: array{name?: string, patches: list<string>},
         * } $answer
         */
        $answer = $this->app->runWorkflow($workflow->name, [
            'instanceId' => $workflow->id,
            'executionId' => ['value' => $workflow->executionId],
            'pastEvents' => $workflow->history,
            'newEvents' => [$turn, ...$events],
            'propagatedHistory' => $workflow->propagatedHistory,
        ]);

        $known = WorkflowVersion::recordedIn($workflow->history)->patches;
        $patches = $answer['version']['patches'] ?? [];
        if (self::isStalledBy($answer['actions'], $known, $patches)) {
            $workflow->inbox = [...$events, ...$workflow->inbox];
            $workflow->isStalled = true;

            return;
        }
        $turn['workflowStarted'] = ['version' => [
            'name' => $answer['version']['name'] ?? null,
            'patches' => array_slice($patches, count($known)),
        ]];
        $workflow->record($turn, $events);
        $workflow->customStatus = $answer['customStatus']['value'] ?? null;
        foreach ($answer['actions'] as $action) {
            $this->actions->carryOut($workflow, $action);
        }
    }

    /**
     * Whether the deployed code cannot continue the workflow: it lacks its version, or one of the patches it has taken.
     *
     * @param list<array<string, mixed>> $actions
     * @param list<string> $known patches recorded in earlier turns
     * @param list<string> $patches patches that the code reports now
     */
    private static function isStalledBy(array $actions, array $known, array $patches): bool
    {
        if (array_key_exists('workflowVersionNotAvailable', $actions[0] ?? [])) {
            return true;
        }
        // Dapr replaces the history of a workflow that continues as new before it compares the patches.
        $continues = array_any(
            $actions,
            static fn(array $action): bool => (
                ($action['completeWorkflow']['workflowStatus'] ?? 0) === WorkflowActionMapper::CONTINUED_AS_NEW
            ),
        );

        return !$continues && array_diff_assoc($known, $patches) !== [];
    }
}
