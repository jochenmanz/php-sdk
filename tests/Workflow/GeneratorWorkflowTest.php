<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\Testing\WorkflowTester;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Previews of 2.0 had workflows that yield their tasks. Such a function would do nothing now.
 */
final class GeneratorWorkflowTest extends TestCase
{
    /**
     * @return array<string, array{Closure(): mixed}>
     */
    public static function registrations(): array
    {
        $old = static function (WorkflowContext $ctx): Generator {
            return yield $ctx->callActivity('Work');
        };

        return [
            'function' => [static fn() => new Registry()->workflow('W', $old)],
            'arrow function' => [static fn() => new Registry()->workflow('W', static fn(WorkflowContext $ctx) => yield $ctx->callActivity('Work'))],
            'class' => [static fn() => new Registry()->workflow('W', YieldingWorkflow::class)],
            'object' => [static fn() => new Registry()->workflow('W', new YieldingWorkflow())],
            'method' => [static fn() => new Registry()->workflow('W', [new YieldingWorkflow(), '__invoke'])],
            'version' => [static fn() => new Registry()->versionedWorkflow('W', ['v1' => static fn(): null => null, 'v2' => $old])],
            'fake' => [static fn() => new WorkflowTester(new Registry())->fakeWorkflow('W', $old)],
        ];
    }

    /**
     * @param Closure(): mixed $register
     */
    #[DataProvider('registrations')]
    public function testAWorkflowThatYieldsIsRefusedWithTheWayOut(Closure $register): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Write $task->await() instead of "yield $task"');
        $register();
    }

    /**
     * Registration cannot see this one. It must not complete with the generator as its result.
     */
    public function testAWorkflowThatReturnsAGeneratorFails(): void
    {
        $workflow = new YieldingWorkflow();
        $registry = new Registry()->workflow('W', static fn(WorkflowContext $ctx): mixed => $workflow($ctx));

        self::assertStringContainsString(
            'Write $task->await() instead of "yield $task"',
            (string) new WorkflowTester($registry)->start('W')->failure()?->errorMessage,
        );
    }
}

final class YieldingWorkflow
{
    public function __invoke(WorkflowContext $ctx): Generator
    {
        return yield $ctx->callActivity('Work');
    }
}
