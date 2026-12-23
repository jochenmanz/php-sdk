<?php

declare(strict_types=1);

namespace Dapr\Tests\Testing\Internal;

use Dapr\Testing\Internal\TestClock;
use Dapr\Testing\Internal\TestedApp;
use Dapr\Testing\Internal\TestedWorkflows;
use Dapr\Testing\Internal\WorkflowActions;
use Dapr\Testing\Internal\WorkflowEngine;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use DateTimeImmutable;
use Generator;
use LogicException;
use PHPUnit\Framework\TestCase;

final class WorkflowEngineTest extends TestCase
{
    /**
     * Each turn replays the whole history, so 250 real turns take seconds. The test starts shortly before the limit.
     */
    public function testALongLoopWithoutContinueAsNewIsReportedAfter250Turns(): void
    {
        $clock = new TestClock(new DateTimeImmutable('2026-01-01T00:00:00Z'));
        $app = new TestedApp(new Registry()->workflow('W', static function (WorkflowContext $context): Generator {
            while (true) {
                yield $context->createTimer(60);
            }
        }));
        $workflows = new TestedWorkflows($clock);
        $engine = new WorkflowEngine($app, $workflows, new WorkflowActions($app, $workflows, $clock), $clock);
        $workflow = $workflows->start('W', null, null);
        $engine->run();
        self::assertSame(1, $workflow->turns);

        $workflow->turns = 247;
        for ($turn = 248; $turn <= 250; $turn++) {
            $clock->deliverNext();
            $engine->run();
            self::assertSame($turn, $workflow->turns);
        }
        $clock->deliverNext();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('continueAsNew()');
        $engine->run();
    }
}
