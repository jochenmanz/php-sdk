<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

/**
 * @internal
 */
enum ConnectionPhase
{
    case Open;

    /** Takes no new calls, and closes in good order: the server asked for it, or the stream IDs are used up. */
    case Draining;

    /** Broken, or closed by us. */
    case Lost;
}
