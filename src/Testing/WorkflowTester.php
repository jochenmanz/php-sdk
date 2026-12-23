<?php

declare(strict_types=1);

namespace Dapr\Testing;

use Closure;
use Dapr\Testing\Internal\TestClock;
use Dapr\Testing\Internal\TestedApp;
use Dapr\Testing\Internal\TestedWorkflow;
use Dapr\Testing\Internal\TestedWorkflows;
use Dapr\Testing\Internal\WorkflowActions;
use Dapr\Testing\Internal\WorkflowEngine;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Internal\Replay\TimerRange;
use Dapr\Workflow\Internal\Worker\JsonPayload;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Runs workflows in a unit test, without Dapr and without waiting.
 *
 * It replays each workflow on every turn, as a worker does, so code that is not deterministic fails here too. Activities
 * run at once. Timers fire when you {@see advance()} the time or {@see WorkflowInstance::finish() finish} a workflow.
 *
 *     $tester = new WorkflowTester($registry)->fakeActivity('Charge', static fn() => 'receipt-1');
 *     $checkout = $tester->start('Checkout', ['id' => 7])->raiseEvent('approved');
 *     self::assertSame('receipt-1', $checkout->finish()->output());
 */
final class WorkflowTester
{
    private readonly TestClock $clock;

    private readonly TestedApp $app;

    private readonly TestedWorkflows $workflows;

    private readonly WorkflowActions $actions;

    private readonly WorkflowEngine $engine;

    /**
     * @param Registry $registry the workflows and activities of the app
     * @param DateTimeImmutable $now time at which the test starts
     */
    public function __construct(Registry $registry, DateTimeImmutable $now = new DateTimeImmutable())
    {
        $this->clock = new TestClock($now);
        $this->app = new TestedApp($registry);
        $this->workflows = new TestedWorkflows($this->clock);
        $this->actions = new WorkflowActions($this->app, $this->workflows, $this->clock);
        $this->engine = new WorkflowEngine($this->app, $this->workflows, $this->actions, $this->clock);
    }

    /**
     * Replaces an activity, or stands in for one of another app.
     *
     * @template TInput of array<array-key, mixed>|scalar|null decoded JSON, never an object
     *
     * @param Closure(ActivityContext, TInput): mixed $activity throw to let the call fail
     */
    public function fakeActivity(string $name, Closure $activity): self
    {
        $this->app->fakeActivity($name, $activity);

        return $this;
    }

    /**
     * Replaces a workflow, such as a child workflow with tests of its own or one of another app.
     *
     * @template TInput of array<array-key, mixed>|scalar|null decoded JSON, never an object
     *
     * @param Closure(WorkflowContext, TInput): mixed $workflow
     */
    public function fakeWorkflow(string $name, Closure $workflow): self
    {
        $this->app->fakeWorkflow($name, $workflow);

        return $this;
    }

    /**
     * Starts a workflow and runs it until it waits for an event or a timer, or ends.
     */
    public function start(string $name, mixed $input = null, ?string $instanceId = null): WorkflowInstance
    {
        $json = JsonPayload::encode($input);
        $workflow = $this->workflows->start($name, $json === null ? null : ['value' => $json], $instanceId);
        $this->engine->run();

        return $this->instance($workflow);
    }

    /**
     * Lets time pass and fires every timer that is due by then.
     *
     * @param int|float|DateInterval $duration seconds or an interval
     *
     * @throws InvalidArgumentException when the duration is negative
     */
    public function advance(int|float|DateInterval $duration): self
    {
        $end = $duration instanceof DateInterval
            ? $this->clock->now->add($duration)
            : TimerRange::after($this->clock->now, $duration);
        if ($end < $this->clock->now) {
            throw new InvalidArgumentException('Time cannot go back in a test');
        }
        while ($this->clock->deliverNext($end)) {
            $this->engine->run();
        }
        $this->clock->moveTo($end);

        return $this;
    }

    /**
     * Replaces the code while workflows are running, as a deployment does. Stalled workflows get another chance.
     */
    public function deploy(Registry $registry): self
    {
        $this->app->deploy($registry);
        $this->workflows->wakeStalled();
        $this->engine->run();

        return $this;
    }

    /**
     * The activity calls so far, in order.
     *
     * @return list<ActivityCall>
     */
    public function activityCalls(?string $name = null): array
    {
        return array_values(array_filter(
            $this->actions->activityCalls,
            static fn(ActivityCall $call): bool => $name === null || $call->name === $name,
        ));
    }

    /**
     * All instances so far, including child workflows and those that a workflow started.
     *
     * @return list<WorkflowInstance>
     */
    public function instances(?string $name = null): array
    {
        return array_values(array_map(
            $this->instance(...),
            array_filter(
                $this->workflows->all,
                static fn(TestedWorkflow $workflow): bool => $name === null || $workflow->name === $name,
            ),
        ));
    }

    private function instance(TestedWorkflow $workflow): WorkflowInstance
    {
        return new WorkflowInstance(
            $workflow,
            function (array $event) use ($workflow): void {
                $this->workflows->deliver($workflow, $event);
                $this->engine->run();
            },
            function (): bool {
                $hasTimer = $this->clock->deliverNext();
                $this->engine->run();

                return $hasTimer;
            },
        );
    }
}
