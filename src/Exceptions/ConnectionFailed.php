<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * No connection to the sidecar could be made, so the request was never sent and nothing happened. Any other
 * {@see SidecarUnavailable} leaves open whether the sidecar acted on the request.
 */
class ConnectionFailed extends SidecarUnavailable {}
