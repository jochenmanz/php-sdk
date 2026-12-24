<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Closure;
use Throwable;

/**
 * An assertion of the test that failed inside a fake. The workflow must not handle it like a failed activity, so the
 * tester throws it once more outside of the workflow.
 *
 * @internal
 */
final class FailedAssertion
{
    private ?Throwable $failure = null;

    /**
     * Lets the test fail if an assertion has failed.
     */
    public function rethrow(): void
    {
        $failure = $this->failure;
        $this->failure = null;
        if ($failure !== null) {
            throw $failure;
        }
    }

    public function watch(Closure $fake): Closure
    {
        return function (mixed ...$arguments) use ($fake): mixed {
            try {
                return $fake(...$arguments);
            } catch (Throwable $failure) {
                throw $this->noted($failure);
            }
        };
    }

    private function noted(Throwable $failure): Throwable
    {
        if (is_a($failure, 'PHPUnit\\Framework\\AssertionFailedError')) {
            $this->failure ??= $failure;
        }

        return $failure;
    }
}
