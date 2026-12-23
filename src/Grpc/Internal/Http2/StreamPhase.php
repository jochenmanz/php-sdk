<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

/**
 * @internal
 */
enum StreamPhase
{
    /** Both sides may send frames. */
    case Open;

    /** The client has nothing more to say, but bytes and END_STREAM wait for the window or for a free slot. */
    case Finishing;

    /** Client sent END_STREAM; server may continue sending. */
    case Finished;

    case Ended;
}
