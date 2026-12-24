<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Closure;
use Dapr\Workflow\Internal\Worker\VersionNotAvailable;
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
    private const string INSTEAD_OF_YIELD =
        'Workflows do not use "yield". Write $task->await() instead of "yield $task", and declare the type that the '
            . 'function returns instead of \Generator.';

    private function __construct() {}

    /**
     * @param callable|string $workflow the ID of a service is not checked: its class is known only once it is built
     *
     * @throws InvalidArgumentException when it is a generator, which would never run
     */
    public static function assertNoGenerator(string $name, callable|string $workflow): void
    {
        if (self::isGenerator($workflow)) {
            throw new InvalidArgumentException("Workflow '{$name}' is a generator. " . self::INSTEAD_OF_YIELD);
        }
    }

    public static function isGenerator(callable|string $workflow): bool
    {
        if (is_string($workflow) && class_exists($workflow)) {
            return method_exists($workflow, '__invoke') && new ReflectionMethod($workflow, '__invoke')->isGenerator();
        }

        return is_callable($workflow) && new ReflectionFunction(Closure::fromCallable($workflow))->isGenerator();
    }

    /**
     * For a generator that registration could not see. The instance waits for a worker with corrected code; failing it
     * would lose it for good.
     */
    public static function outdated(string $what): VersionNotAvailable
    {
        return new VersionNotAvailable($what . ' ' . self::INSTEAD_OF_YIELD);
    }
}
