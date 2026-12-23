<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\DaprException;

/**
 * The connection of a session takes no new calls, so the work in progress cannot be reported on it. No failure: the
 * sidecar or a proxy closes the connection in good order, and the work comes again on the next one.
 *
 * @internal
 */
final class SessionDrained extends DaprException {}
