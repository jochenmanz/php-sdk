<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

/**
 * One step the orchestrator asks the sidecar to take. The variants are the complete set the executor and the
 * worker produce, and `WorkflowActionMapper` is the only code that turns them into protocol messages.
 *
 * An action does not know its sequence ID: that is its key in `OrchestrationResult::$actions`.
 *
 * @internal
 */
interface OrchestrationAction {}
