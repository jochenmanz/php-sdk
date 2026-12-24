<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Internal\Replay\WorkflowFunction;
use Dapr\Workflow\NotRegisteredException;
use Dapr\Workflow\Registry;

/**
 * The workflows and activities of a {@see Registry}, for the code that runs them.
 *
 * @internal
 */
final class RegisteredHandlers
{
    /** @var array<string, non-empty-array<array-key, callable|string>> by name and version; `''` is the code without a version */
    private array $workflows = [];

    /** @var array<string, callable|string> */
    private array $activities = [];

    private bool $isFrozen = false;

    public function __construct(
        private readonly ?HandlerResolver $resolver,
    ) {}

    /**
     * @param array<array-key, callable|string> $versions
     *
     * @throws \InvalidArgumentException when the name is taken, there is no version, or one is a generator
     * @throws IllegalStateTransition when frozen
     */
    public function addWorkflow(string $name, array $versions): void
    {
        $this->assertOpen();
        if ($versions === []) {
            throw new \InvalidArgumentException("Workflow '{$name}' needs at least one version.");
        }
        if (array_key_exists($name, $this->workflows)) {
            throw new \InvalidArgumentException("Workflow '{$name}' is already registered.");
        }
        foreach ($versions as $workflow) {
            WorkflowFunction::assertNoGenerator($name, $workflow);
        }
        $this->workflows[$name] = $versions;
    }

    /**
     * @throws \InvalidArgumentException when the name is taken
     * @throws IllegalStateTransition when frozen
     */
    public function addActivity(string $name, callable|string $activity): void
    {
        $this->assertOpen();
        if (array_key_exists($name, $this->activities)) {
            throw new \InvalidArgumentException("Activity '{$name}' is already registered.");
        }
        $this->activities[$name] = $activity;
    }

    /**
     * Ends registration, so that every worker in the process serves the same set of names.
     */
    public function freeze(): void
    {
        $this->isFrozen = true;
    }

    /**
     * Returns the version that a new instance of the workflow gets, or null when the workflow has no versions.
     *
     * @throws NotRegisteredException when the workflow is not registered
     */
    public function currentVersion(string $name): ?string
    {
        $version = (string) array_key_last($this->versions($name));

        return $version === '' ? null : $version;
    }

    /**
     * @param ?string $version null for the code without a version
     *
     * @throws NotRegisteredException when the workflow is not registered
     * @throws VersionNotAvailable when this version of it is missing, or is a generator
     */
    public function workflow(string $name, ?string $version = null): callable
    {
        // An instance with a version waits even if the whole workflow is missing, as after a rollback.
        $versions = $version === null ? $this->versions($name) : $this->workflows[$name] ?? [];

        $workflow = HandlerInstance::of(
            $this->resolver,
            $versions[$version ?? ''] ?? throw new VersionNotAvailable(
                $version === null
                    ? "Workflow '{$name}' has only named versions, but the instance started without one."
                    : "Version '{$version}' of workflow '{$name}' is not registered.",
            ),
        );

        return WorkflowFunction::isGenerator($workflow)
            ? throw WorkflowFunction::outdated("Workflow '{$name}' is a generator.")
            : $workflow;
    }

    /**
     * @throws NotRegisteredException when the activity is not registered
     */
    public function activity(string $name): callable
    {
        return HandlerInstance::of(
            $this->resolver,
            $this->activities[$name] ?? throw new NotRegisteredException("Activity '{$name}' is not registered."),
        );
    }

    /**
     * @return non-empty-array<array-key, callable|string>
     */
    private function versions(string $name): array
    {
        return $this->workflows[$name] ?? throw new NotRegisteredException("Workflow '{$name}' is not registered.");
    }

    private function assertOpen(): void
    {
        if ($this->isFrozen) {
            throw new IllegalStateTransition(
                'Register workflows and activities before the worker or the app handler starts.',
            );
        }
    }
}
