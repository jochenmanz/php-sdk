<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

final class WaitTimedOut extends \RuntimeException implements DaprThrowable {}
