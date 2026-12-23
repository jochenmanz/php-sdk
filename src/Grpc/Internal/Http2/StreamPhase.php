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

    /** Client sent END_STREAM; server may continue sending. */
    case Finished;

    case Ended;
}
