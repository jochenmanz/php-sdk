<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use RuntimeException;

class ObjectCreationFailed extends RuntimeException implements DaprThrowable {}
