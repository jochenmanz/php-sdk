<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * A wait for an outside condition, such as a workflow reaching a status, ran past its timeout. The condition may still
 * be met later.
 */
class WaitTimedOut extends \RuntimeException implements DaprThrowable {}
