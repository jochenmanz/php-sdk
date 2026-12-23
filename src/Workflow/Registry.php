<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\AppCallback\HandlerResolver;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Internal\Worker\HandlerInstance;
use Dapr\Workflow\Internal\Worker\VersionNotAvailable;

/**
 * Registry of workflows and activities keyed by name.
 *
 * A workflow receives a {@see WorkflowContext} and its input; an activity receives an {@see ActivityContext} and its
 * input. With a resolver, strings always identify services. Pass a closure for a PHP function. Handlers are resolved fresh on every turn
 * and activity invocation, so without a DI container a class starts with fresh state each time.
 */
final class Registry
{
    /** @var array<string, non-empty-array<array-key, callable|string>> by name and version; `''` is the code without a version */
    private array $workflows = [];

    /** @var array<string, callable|string> */
    private array $activities = [];

    private bool $frozen = false;

    public function __construct(
        private readonly ?HandlerResolver $resolver = null,
    ) {}

    /**
     * @param callable|string $workflow `fn(WorkflowContext $context, mixed $input): mixed`, or a class name
     *
     * @throws RegistryException when the name is taken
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
     * @param non-empty-array<array-key, callable|string> $versions handlers as in {@see workflow()}, by version, such as
     *                                                              `['v1' => CheckoutV1::class, 'v2' => CheckoutV2::class]`
     *
     * @throws RegistryException when the name is taken or there is no version
     * @throws IllegalStateTransition when the registry is in use already
     */
    public function versionedWorkflow(string $name, array $versions): self
    {
        $this->assertOpen();
        if ($versions === []) {
            throw new RegistryException("Workflow '{$name}' needs at least one version.");
        }
        if (array_key_exists($name, $this->workflows)) {
            throw new RegistryException("Workflow '{$name}' is already registered.");
        }
        $this->workflows[$name] = $versions;

        return $this;
    }

    /**
     * @param callable|string $activity `fn(ActivityContext $context, mixed $input): mixed`, or a class name
     *
     * @throws RegistryException when the name is taken
     * @throws IllegalStateTransition when the registry is in use already
     */
    public function activity(string $name, callable|string $activity): self
    {
        $this->assertOpen();
        if (array_key_exists($name, $this->activities)) {
            throw new RegistryException("Activity '{$name}' is already registered.");
        }
        $this->activities[$name] = $activity;

        return $this;
    }

    /**
     * Returns the version that a new instance of the workflow gets, or null when the workflow has no versions.
     *
     * @throws RegistryException when the workflow is not registered
     *
     * @internal
     */
    public function currentVersion(string $name): ?string
    {
        $version = (string) array_key_last($this->versions($name));

        return $version === '' ? null : $version;
    }

    /**
     * @param ?string $version null for the code without a version
     *
     * @throws RegistryException when the workflow is not registered
     * @throws VersionNotAvailable when this version of it is missing
     *
     * @internal
     */
    public function getWorkflow(string $name, ?string $version = null): callable
    {
        // An instance with a version waits even if the whole workflow is missing, as after a rollback.
        $versions = $version === null ? $this->versions($name) : $this->workflows[$name] ?? [];

        return HandlerInstance::of(
            $this->resolver,
            $versions[$version ?? ''] ?? throw new VersionNotAvailable(
                $version === null
                    ? "Workflow '{$name}' has only named versions, but the instance started without one."
                    : "Version '{$version}' of workflow '{$name}' is not registered.",
            ),
        );
    }

    /**
     * @throws RegistryException when the activity is not registered
     *
     * @internal
     */
    public function getActivity(string $name): callable
    {
        return HandlerInstance::of(
            $this->resolver,
            $this->activities[$name] ?? throw new RegistryException("Activity '{$name}' is not registered."),
        );
    }

    /**
     * Freezes registrations so every worker in the process serves the same set of names.
     *
     * @internal
     */
    public function freeze(): void
    {
        $this->frozen = true;
    }

    /**
     * @return non-empty-array<array-key, callable|string>
     */
    private function versions(string $name): array
    {
        return $this->workflows[$name] ?? throw new RegistryException("Workflow '{$name}' is not registered.");
    }

    private function assertOpen(): void
    {
        if ($this->frozen) {
            throw new IllegalStateTransition(
                'Register workflows and activities before the worker or the app handler starts.',
            );
        }
    }
}
