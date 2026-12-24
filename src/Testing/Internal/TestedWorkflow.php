<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\Internal\Worker\WorkflowActionMapper;
use Dapr\Workflow\WorkflowStatus;

/**
 * What a sidecar would store about one workflow instance.
 *
 * @internal
 */
// @mago-expect lint:too-many-properties — the parts of a stored instance
final class TestedWorkflow
{
    /** The app ID that callees see; Dapr always sends one. */
    private const string APP_UNDER_TEST = 'app-under-test';

    private const array EXTERNAL = ['eventRaised', 'executionSuspended', 'executionResumed', 'executionTerminated'];

    public WorkflowStatus $status = WorkflowStatus::Pending;

    /** Whether the deployed code lacks the version or a patch of this instance. It keeps the status it had before. */
    public bool $isStalled = false;

    /** @var list<array<string, mixed>> history events as messages */
    public array $history = [];

    /** @var list<array<string, mixed>> events that arrived but were not handled yet */
    public array $inbox = [];

    /** Continue-as-new starts another generation, for which timers and results of the previous one mean nothing. */
    public int $generation = 0;

    /** Turns that this generation has taken. */
    public int $turns = 0;

    public ?string $result = null;

    public ?string $customStatus = null;

    /** @var array<string, mixed>|null */
    public ?array $failure = null;

    /** @var array{scope: int, chunks: list<array<string, mixed>>}|null what the caller has shared, as a message */
    public ?array $propagatedHistory = null;

    private readonly int $parentGeneration;

    /**
     * @param string $executionId unique to every start and generation
     * @param ?string $appId the other app that runs it; null for the app under test
     * @param ?self $parent the workflow that waits for this one, at sequence ID `$parentTaskId`
     */
    // @mago-expect lint:excessive-parameter-list — the identity of the instance and its place among the others
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public string $executionId,
        private readonly ?self $parent = null,
        public readonly int $parentTaskId = 0,
        public readonly ?string $appId = null,
    ) {
        $this->parentGeneration = $parent->generation ?? 0;
    }

    /**
     * The workflow that waits for this one. Null also when it has continued as new since, and so waits no longer.
     */
    public function parent(): ?self
    {
        return $this->parent?->generation === $this->parentGeneration ? $this->parent : null;
    }

    /**
     * The history that this workflow passes to an activity or workflow that it calls.
     *
     * @param int $scope as in the protocol; 0 for nothing
     *
     * @return array{scope: int, chunks: list<array<string, mixed>>}|null
     */
    public function share(int $scope): ?array
    {
        if ($scope === 0) {
            return null;
        }
        $codec = new Codec();
        $received = $scope === WorkflowActionMapper::LINEAGE ? $this->propagatedHistory['chunks'] ?? [] : [];

        return [
            'scope' => $scope,
            'chunks' => [
                ...$received,
                [
                    'appId' => $this->appId ?? self::APP_UNDER_TEST,
                    'instanceId' => $this->id,
                    'workflowName' => $this->name,
                    'rawEvents' => array_map(static fn(array $event): string => $codec->encode(
                        'HistoryEvent',
                        $event,
                    ), $this->history),
                ],
            ],
        ];
    }

    public function isReady(): bool
    {
        return $this->inbox !== [] && !$this->isStalled && !$this->status->isTerminal();
    }

    /**
     * Adds the events of a turn to the history. A suspended workflow takes turns too, and stays suspended.
     *
     * @param array<string, mixed> $turn the `workflowStarted` event
     * @param list<array<string, mixed>> $events
     */
    public function record(array $turn, array $events): void
    {
        $this->history = [...$this->history, $turn, ...$events];
        $isSuspended = $this->status === WorkflowStatus::Suspended;
        foreach ($events as $event) {
            $isSuspended = match (true) {
                array_key_exists('executionSuspended', $event) => true,
                array_key_exists('executionResumed', $event) => false,
                default => $isSuspended,
            };
        }
        $this->status = $isSuspended ? WorkflowStatus::Suspended : WorkflowStatus::Running;
    }

    /**
     * @param array{seconds: int, nanos: int} $time
     * @param array{value: string}|null $input
     * @param list<array<string, mixed>> $carried events that the previous generation did not consume
     */
    public function restart(string $executionId, array $time, ?array $input, array $carried): void
    {
        $this->executionId = $executionId;
        $this->generation++;
        $this->turns = 0;
        // Dapr passes on what a workflow has received, with the history of the generation that ends.
        $this->propagatedHistory = $this->share($this->propagatedHistory['scope'] ?? 0);
        $this->history = [];
        // Results of activities, child workflows and timers belong to the previous generation.
        $external = array_filter(
            $this->inbox,
            static fn(array $event): bool => array_intersect(self::EXTERNAL, array_keys($event)) !== [],
        );
        $this->inbox = [self::started($this->name, $input, $time), ...$carried, ...array_values($external)];
    }

    /**
     * @param array{value: string}|null $input
     * @param array{seconds: int, nanos: int} $time
     *
     * @return array<string, mixed>
     */
    public static function started(string $name, ?array $input, array $time): array
    {
        return ['eventId' => -1, 'timestamp' => $time, 'executionStarted' => ['name' => $name, 'input' => $input]];
    }
}
