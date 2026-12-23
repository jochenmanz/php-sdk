<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\DaprException;

/** @internal An HTTP response that cannot complete the dispatched work item. */
final class InvalidDispatchResponse extends DaprException {}
