<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Closure;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionMethod;

/**
 * Checks what an app registers as a workflow.
 *
 * @internal
 */
final class WorkflowFunction
{
    public const string INSTEAD_OF_YIELD =
        'Workflows do not use "yield". Write $task->await() instead of "yield $task", and declare the type that the '
            . 'function returns instead of \Generator. Running instances continue after the change.';

    private function __construct() {}

    /**
     * @param callable|string $workflow a class that is not known yet, such as the ID of a service, is not checked
     *
     * @throws InvalidArgumentException when it is a generator, which would never run
     */
    public static function assertNoGenerator(string $name, callable|string $workflow): void
    {
        $function = match (true) {
            is_string($workflow) && class_exists($workflow) => method_exists($workflow, '__invoke')
                ? new ReflectionMethod($workflow, '__invoke')
                : null,
            is_callable($workflow) => new ReflectionFunction(Closure::fromCallable($workflow)),
            default => null,
        };
        if ($function?->isGenerator()) {
            throw new InvalidArgumentException("Workflow '{$name}' is a generator. " . self::INSTEAD_OF_YIELD);
        }
    }
}
