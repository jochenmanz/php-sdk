<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

/**
 * @internal
 */
enum StreamPhase
{
    /** Both sides may send. */
    case Open;

    /** Our side is done; the server may go on. */
    case Finished;

    case Ended;
}
