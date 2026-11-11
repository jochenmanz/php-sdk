<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

// @mago-expect lint:too-many-methods — expose registration, lookup and lifecycle operations through one registry
/**
 * Registry for workflow and activity definitions.
 */
class Registry
{
    /** @var array<string, callable> */
    private array $orchestrators = [];

    /** @var array<string, callable> */
    private array $activities = [];

    private bool $frozen = false;

    /**
     * Register a workflow orchestrator.
     *
     * @param callable $fn Workflow function: fn(WorkflowContext $ctx, mixed $input): mixed
     */
    public function addOrchestrator(callable $fn): void
    {
        $this->assertNotFrozen();
        $name = $this->getFunctionName($fn, 'addNamedOrchestrator');
        $this->addNamedOrchestrator($name, $fn);
    }

    /**
     * Register a workflow orchestrator with a specific name.
     */
    public function addNamedOrchestrator(string $name, callable $fn): void
    {
        $this->assertNotFrozen();

        if (array_key_exists($name, $this->orchestrators)) {
            throw new \RuntimeException("Orchestrator '{$name}' is already registered.");
        }

        $this->orchestrators[$name] = $fn;
    }

    /**
     * Register an activity.
     *
     * @param callable $fn Activity function: fn(ActivityContext $ctx, mixed $input): mixed
     */
    public function addActivity(callable $fn): void
    {
        $this->assertNotFrozen();
        $name = $this->getFunctionName($fn, 'addNamedActivity');
        $this->addNamedActivity($name, $fn);
    }

    /**
     * Register an activity with a specific name.
     */
    public function addNamedActivity(string $name, callable $fn): void
    {
        $this->assertNotFrozen();

        if (array_key_exists($name, $this->activities)) {
            throw new \RuntimeException("Activity '{$name}' is already registered.");
        }

        $this->activities[$name] = $fn;
    }

    /**
     * Get an orchestrator by name.
     */
    public function getOrchestrator(string $name): callable
    {
        if (!array_key_exists($name, $this->orchestrators)) {
            throw new \RuntimeException("Orchestrator '{$name}' is not registered.");
        }

        return $this->orchestrators[$name];
    }

    /**
     * Get an activity by name.
     */
    public function getActivity(string $name): callable
    {
        if (!array_key_exists($name, $this->activities)) {
            throw new \RuntimeException("Activity '{$name}' is not registered.");
        }

        return $this->activities[$name];
    }

    /**
     * Check if an orchestrator is registered.
     */
    public function hasOrchestrator(string $name): bool
    {
        return array_key_exists($name, $this->orchestrators);
    }

    /**
     * Check if an activity is registered.
     */
    public function hasActivity(string $name): bool
    {
        return array_key_exists($name, $this->activities);
    }

    /**
     * Get all registered orchestrator names.
     *
     * @return string[]
     */
    public function getOrchestratorNames(): array
    {
        return array_keys($this->orchestrators);
    }

    /**
     * Get all registered activity names.
     *
     * @return string[]
     */
    public function getActivityNames(): array
    {
        return array_keys($this->activities);
    }

    /**
     * Close the registry to further registration. A worker does this once it has connected, and the registry stays
     * closed for good: it is the mark of a runtime that has run.
     */
    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }

    /**
     * @deprecated Use freeze()
     */
    public function markRunning(): void
    {
        $this->freeze();
    }

    /**
     * @deprecated Use isFrozen(). It never meant that a worker is serving right now, only that one connected once.
     */
    public function isRunning(): bool
    {
        return $this->isFrozen();
    }

    private function assertNotFrozen(): void
    {
        if ($this->frozen) {
            throw new \RuntimeException(
                'Cannot register workflows or activities once the worker has started running: the registry is frozen.',
            );
        }
    }

    /**
     * Derive the registration name of a callable. A closure carries no name of its own, and its parameter types do
     * not identify it (two workflows can both take a WorkflowContext), so it must be registered by name.
     *
     * @param mixed $fn The public registration methods enforce PHP's callable contract.
     */
    private function getFunctionName(mixed $fn, string $namedMethod): string
    {
        if (is_array($fn) && (is_string($fn[0] ?? null) || is_object($fn[0] ?? null)) && is_string($fn[1] ?? null)) {
            $class = is_string($fn[0]) ? $fn[0] : $fn[0]::class;
            return $class . '.' . $fn[1];
        }

        if ($fn instanceof \Closure) {
            throw new \RuntimeException(
                "Cannot determine a name for a closure. Register it with {$namedMethod}() and an explicit name.",
            );
        }

        if (is_string($fn)) {
            return $fn;
        }

        throw new \RuntimeException('Invalid callable type.');
    }
}
