<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use RuntimeException;

final class ObjectCreationFailed extends RuntimeException implements DaprThrowable {}
