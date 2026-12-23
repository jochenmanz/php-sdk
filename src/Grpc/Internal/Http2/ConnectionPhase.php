<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

/**
 * @internal
 */
enum ConnectionPhase
{
    case Open;

    /** Stops accepting new calls and drains gracefully (triggered by server GOAWAY or exhausted stream IDs). */
    case Draining;

    /** Broken or closed locally. */
    case Lost;
}
