<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * The request never got an HTTP response: the sidecar is not running, not reachable on the configured port, or the
 * connection failed or timed out. The transport's exception is the previous exception.
 *
 * Whether a write took effect is unknown, unless this is the subclass {@see ConnectionFailed}.
 */
class SidecarUnavailable extends DaprException {}
