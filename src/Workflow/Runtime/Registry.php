<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\AppCallback\HandlerResolver;
use Dapr\Exceptions\IllegalStateTransition;

/**
 * Registry of workflows and activities keyed by name.
 *
 * A workflow receives a {@see WorkflowContext} and its input; an activity receives an {@see ActivityContext} and its
 * input. With a resolver, strings always identify services. Pass a closure for a PHP function. Handlers are resolved fresh on every turn
 * and activity invocation, so without a DI container a class starts with fresh state each time.
 */
final class Registry
{
    /** @var array<string, callable|string> */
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
        $this->assertOpen();
        if (array_key_exists($name, $this->workflows)) {
            throw new RegistryException("Workflow '{$name}' is already registered.");
        }
        $this->workflows[$name] = $workflow;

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
     * @throws RegistryException when the workflow is not registered
     *
     * @internal
     */
    public function getWorkflow(string $name): callable
    {
        return $this->callable(
            $this->workflows[$name] ?? throw new RegistryException("Workflow '{$name}' is not registered."),
        );
    }

    /**
     * @throws RegistryException when the activity is not registered
     *
     * @internal
     */
    public function getActivity(string $name): callable
    {
        return $this->callable(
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

    private function assertOpen(): void
    {
        if ($this->frozen) {
            throw new IllegalStateTransition(
                'Register workflows and activities before the worker or the app handler starts.',
            );
        }
    }

    private function callable(callable|string $handler): callable
    {
        if (!is_string($handler) || $this->resolver === null && is_callable($handler)) {
            return $handler;
        }
        $built = $this->resolver?->resolve($handler) ?? self::create($handler);

        // @mago-expect analysis:impossible-type-comparison,never-return — mago does not see that an object may be invokable
        return is_callable($built)
            ? $built
            : throw new RegistryException($built::class . ' must have an __invoke() method.');
    }

    private static function create(string $class): object
    {
        if (!class_exists($class)) {
            throw new RegistryException("'{$class}' is neither callable nor a class.");
        }

        // @mago-expect analysis:unknown-class-instantiation — verified with class_exists() above
        return new $class();
    }
}
