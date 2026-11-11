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

    private bool $isRunning = false;

    /**
     * Register a workflow orchestrator.
     *
     * @param callable $fn Workflow function: fn(WorkflowContext $ctx, mixed $input): mixed
     */
    public function addOrchestrator(callable $fn): void
    {
        $this->assertNotRunning();
        $name = $this->getFunctionName($fn);
        $this->addNamedOrchestrator($name, $fn);
    }

    /**
     * Register a workflow orchestrator with a specific name.
     */
    public function addNamedOrchestrator(string $name, callable $fn): void
    {
        $this->assertNotRunning();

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
        $this->assertNotRunning();
        $name = $this->getFunctionName($fn);
        $this->addNamedActivity($name, $fn);
    }

    /**
     * Register an activity with a specific name.
     */
    public function addNamedActivity(string $name, callable $fn): void
    {
        $this->assertNotRunning();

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
     * Mark the registry as running (prevents further registration).
     */
    public function markRunning(): void
    {
        $this->isRunning = true;
    }

    /**
     * Check if the registry is running.
     */
    public function isRunning(): bool
    {
        return $this->isRunning;
    }

    private function assertNotRunning(): void
    {
        if ($this->isRunning) {
            throw new \RuntimeException('Cannot register workflows or activities while the worker is running.');
        }
    }

    /**
     * Extract the function name from a callable.
     */
    private function getFunctionName(callable $fn): string
    {
        if (is_array($fn)) {
            $class = is_string($fn[0]) ? $fn[0] : $fn[0]::class;
            return $class . '.' . $fn[1];
        }

        if ($fn instanceof \Closure) {
            $reflection = new \ReflectionFunction($fn);
            $params = $reflection->getParameters();
            if ($params !== [] && $params[0]->hasType()) {
                $type = $params[0]->getType();
                if ($type instanceof \ReflectionNamedType) {
                    $typeName = $type->getName();
                    $separator = strrpos($typeName, '\\');

                    return $separator === false
                        ? $typeName
                        : substr($typeName, $separator + 1);
                }
            }
            $file = $reflection->getFileName();
            $line = $reflection->getStartLine();
            throw new \RuntimeException(
                "Cannot determine name for anonymous function at {$file}:{$line}. "
                . 'Use addNamedOrchestrator/addNamedActivity instead.',
            );
        }

        if (is_string($fn)) {
            return (string) $fn;
        }

        throw new \RuntimeException('Invalid callable type.');
    }
}
