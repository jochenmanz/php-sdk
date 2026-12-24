<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\Testing\WorkflowTester;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use Dapr\Workflow\WorkflowStatus;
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
     * Registration cannot see these. The instance must neither complete with a generator as its result nor fail for good:
     * it goes on once the code is corrected.
     */
    public function testAnInstanceOfAnUnseenGeneratorWaitsForCorrectedCode(): void
    {
        $old = new YieldingWorkflow();
        $services = new class($old) implements HandlerResolver {
            public function __construct(
                private readonly object $service,
            ) {}

            #[\Override]
            public function resolve(string $id): object
            {
                return $this->service;
            }
        };
        $registries = [
            'returned by the function' => new Registry()->workflow('W', static fn(WorkflowContext $ctx): mixed => $old($ctx)),
            'service with an ID' => Registry::ofServices($services)->workflow('W', 'app.workflow'),
        ];
        $new = new Registry()
            ->workflow('W', static fn(WorkflowContext $ctx): mixed => $ctx->callActivity('Work')->await())
            ->activity('Work', static fn(): string => 'done');
        foreach ($registries as $title => $registry) {
            $tester = new WorkflowTester($registry);
            $instance = $tester->start('W');
            self::assertSame(WorkflowStatus::Stalled, $instance->status(), $title);
            $tester->deploy($new);
            self::assertSame('done', $instance->output(), $title);
        }
    }
}

final class YieldingWorkflow
{
    public function __invoke(WorkflowContext $ctx): Generator
    {
        return yield $ctx->callActivity('Work');
    }
}
