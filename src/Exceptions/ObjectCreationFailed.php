<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use RuntimeException;

/**
 * An {@see \Dapr\Actors\ObjectFactory} could not build the requested object.
 */
class ObjectCreationFailed extends RuntimeException implements DaprThrowable {}
