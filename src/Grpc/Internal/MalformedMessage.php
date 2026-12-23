<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use Dapr\Exceptions\DaprException;

/**
 * Received bytes that do not form a valid protobuf message or HTTP/2 frame (protocol or version mismatch).
 *
 * @internal
 */
final class MalformedMessage extends DaprException {}
