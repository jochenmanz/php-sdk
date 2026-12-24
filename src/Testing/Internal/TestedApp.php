<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Closure;
use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\Internal\Replay\WorkflowFunction;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Registry;
use LogicException;
use Psr\Log\NullLogger;

/**
 * Runs the workflows and activities of the app under test as its worker does, with fakes in place of some of them.
 *
 * @internal
 */
final class TestedApp
{
    private readonly Codec $codec;

    /** @var array<string, Closure> */
    private array $fakeActivities = [];

    /** @var array<string, Closure> */
    private array $fakeWorkflows = [];

    public function __construct(
        private Registry $registry,
        public readonly FailedAssertion $failedAssertion = new FailedAssertion(),
    ) {
        $this->codec = new Codec();
    }

    public function deploy(Registry $registry): void
    {
        $this->registry = $registry;
    }

    public function fakeActivity(string $name, Closure $activity): void
    {
        $this->fakeActivities[$name] = $this->failedAssertion->watch($activity);
    }

    public function fakeWorkflow(string $name, Closure $workflow): void
    {
        WorkflowFunction::assertNoGenerator($name, $workflow);
        $this->fakeWorkflows[$name] = $this->failedAssertion->watch($workflow);
    }

    /**
     * @param array<string, mixed> $request a `WorkflowRequest`
     *
     * @return array<string, mixed> the `WorkflowResponse`
     */
    public function runWorkflow(string $name, array $request): array
    {
        $fake = $this->fakeWorkflows[$name] ?? null;

        return $this->execute(
            $fake === null ? $this->registry : new Registry()->workflow($name, $fake),
            ['workflowRequest' => $request],
            'WorkflowResponse',
        );
    }

    /**
     * @param array<string, mixed> $request an `ActivityRequest`
     *
     * @return array<string, mixed> the `ActivityResponse`
     */
    public function runActivity(string $name, array $request): array
    {
        $fake = $this->fakeActivities[$name] ?? null;

        return $this->execute(
            $fake === null ? $this->registry : new Registry()->activity($name, $fake),
            ['activityRequest' => $request],
            'ActivityResponse',
        );
    }

    /**
     * @param ?string $appId the other app that the activity runs in; null for the app under test
     *
     * @throws LogicException when it runs in another app and the test has no fake of it
     */
    public function assertHasActivity(string $name, ?string $appId): void
    {
        self::assertFaked($this->fakeActivities[$name] ?? null, "Activity '{$name}'", $appId);
    }

    /**
     * @param ?string $appId the other app that the workflow runs in; null for the app under test
     *
     * @throws LogicException when it runs in another app and the test has no fake of it
     */
    public function assertHasWorkflow(string $name, ?string $appId): void
    {
        self::assertFaked($this->fakeWorkflows[$name] ?? null, "Workflow '{$name}'", $appId);
    }

    private static function assertFaked(?Closure $fake, string $what, ?string $appId): void
    {
        if ($appId !== null && $fake === null) {
            throw new LogicException("{$what} runs in the app '{$appId}'. Give the tester a fake of it.");
        }
    }

    /**
     * Sends a work item through the worker's executor as the bytes that a worker would receive.
     *
     * @param array<string, mixed> $workItem
     *
     * @return array<string, mixed>
     */
    private function execute(Registry $registry, array $workItem, string $answer): array
    {
        $result = new LocalExecutor($registry, new NullLogger())->execute($this->codec->encode('WorkItem', $workItem));

        return $this->codec->decode($answer, (string) $result?->message);
    }
}
