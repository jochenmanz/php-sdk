<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/**
 * @internal
 */
enum TransmissionPhase
{
    /** No attempt has ended yet, so nothing is known. */
    case Unknown;

    /** Every attempt so far failed before a byte of the request left the process. */
    case NotSent;

    /** Final: some attempt may have reached the sidecar. */
    case MaybeSent;
}
