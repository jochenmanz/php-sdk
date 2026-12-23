<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * No connection to the sidecar could be established, so no bytes were sent and the sidecar did not act.
 * Any other {@see SidecarUnavailable} leaves the outcome unknown.
 */
final class ConnectionFailed extends SidecarUnavailable {}
