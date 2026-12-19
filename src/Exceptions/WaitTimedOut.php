<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

class WaitTimedOut extends \RuntimeException implements DaprThrowable {}
