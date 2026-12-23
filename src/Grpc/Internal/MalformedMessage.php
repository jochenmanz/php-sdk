<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use Dapr\Exceptions\DaprException;

/**
 * Bytes that are not the protobuf message or HTTP/2 frame they should be: the peer speaks another version or protocol.
 *
 * @internal
 */
final class MalformedMessage extends DaprException {}
