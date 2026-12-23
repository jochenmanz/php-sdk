<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\Internal\Replay\OrchestrationResult;

/**
 * An executor whose history may be written as arrays; see {@see HistoryEventArrays}.
 */
final class ArrayHistoryExecutor extends OrchestrationExecutor
{
    #[\Override]
    public function execute(
        callable $orchestrator,
        mixed $input,
        array $pastEvents = [],
        array $newEvents = [],
    ): OrchestrationResult {
        return parent::execute(
            $orchestrator,
            $input,
            array_map(HistoryEventArrays::read(...), $pastEvents),
            array_map(HistoryEventArrays::read(...), $newEvents),
        );
    }
}
