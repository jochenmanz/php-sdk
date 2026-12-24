<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\AppCallback\Internal\ObjectFactoryHandlerResolver;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Internal\Worker\RegisteredHandlers;

/**
 * Registry of workflows and activities keyed by name.
 *
 * A workflow receives a {@see WorkflowContext} and its input; an activity receives an {@see ActivityContext} and its
 * input. With a factory, strings always name classes. Pass a closure for a PHP function. Handlers are resolved fresh on every turn
 * and activity invocation, so without a DI container a class starts with fresh state each time.
 */
final class Registry
{
    private RegisteredHandlers $handlers;

    /**
     * @param ?ObjectFactory $factory creates the classes that are registered by name; without one, their constructors must
     *                                need nothing
     */
    public function __construct(?ObjectFactory $factory = null)
    {
        $this->handlers = new RegisteredHandlers($factory === null ? null : new ObjectFactoryHandlerResolver($factory));
    }

    /**
     * @internal the framework bridges register the IDs of services
     */
    public static function ofServices(HandlerResolver $resolver): self
    {
        $registry = new self();
        $registry->handlers = new RegisteredHandlers($resolver);

        return $registry;
    }

    /**
     * @template TInput of array<array-key, mixed>|scalar|null decoded JSON, never an object
     *
     * @param (callable(WorkflowContext, TInput): mixed)|string $workflow a function or a class name
     *
     * @throws \InvalidArgumentException when the name is taken, or the function is a generator (uses `yield`)
     * @throws IllegalStateTransition when the registry is in use already
     */
    public function workflow(string $name, callable|string $workflow): self
    {
        return $this->versionedWorkflow($name, ['' => $workflow]);
    }

    /**
     * Registers several versions of a workflow, so that running instances keep the code they started with.
     *
     * New instances get the last version of the list. The empty version `''` serves the instances that were started
     * before the workflow had versions. An instance whose version is missing here waits, with the status `STALLED`,
     * until this worker is replaced by one that has it.
     *
     * @param non-empty-array<array-key, (callable(WorkflowContext, never): mixed)|string> $versions handlers as in
     *        {@see workflow()}, by version, such as `['v1' => CheckoutV1::class, 'v2' => CheckoutV2::class]`
     *
     * @throws \InvalidArgumentException when the name is taken, there is no version, or one is a generator (uses `yield`)
     * @throws IllegalStateTransition when the registry is in use already
     */
    public function versionedWorkflow(string $name, array $versions): self
    {
        $this->handlers->addWorkflow($name, $versions);

        return $this;
    }

    /**
     * @template TInput of array<array-key, mixed>|scalar|null decoded JSON, never an object
     *
     * @param (callable(ActivityContext, TInput): mixed)|string $activity a function, or a class name
     *
     * @throws \InvalidArgumentException when the name is taken
     * @throws IllegalStateTransition when the registry is in use already
     */
    public function activity(string $name, callable|string $activity): self
    {
        $this->handlers->addActivity($name, $activity);

        return $this;
    }

    /**
     * @internal the workers and the app handler look the handlers up here
     */
    public function handlers(): RegisteredHandlers
    {
        return $this->handlers;
    }
}
