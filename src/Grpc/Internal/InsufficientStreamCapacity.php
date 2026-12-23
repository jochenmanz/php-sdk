<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use Dapr\Exceptions\DaprException;

/** @internal The peer cannot support the RPCs that must run on the same connection. */
final class InsufficientStreamCapacity extends DaprException {}
