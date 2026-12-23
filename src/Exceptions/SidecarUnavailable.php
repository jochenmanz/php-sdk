<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * No HTTP response was received from the sidecar: it is not running, unreachable on the configured port, or the
 * connection dropped or timed out. The underlying transport exception is attached as the previous exception.
 *
 * Unless this is a {@see ConnectionFailed}, whether a write took effect is unknown.
 */
class SidecarUnavailable extends DaprException {}
