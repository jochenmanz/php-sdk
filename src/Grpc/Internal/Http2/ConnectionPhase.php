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

    /** Gone after it was draining, whatever ended it: calls that were cut off are part of the shutdown. */
    case Drained;

    /** Broken or closed locally, without a shutdown that the sidecar had announced. */
    case Lost;
}
