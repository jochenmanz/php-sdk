<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * Implemented by every exception intentionally thrown by the SDK, so `catch (DaprThrowable $e)` covers all of them:
 *
 * - {@see DaprException} and its subclasses: sidecar rejected a call, was unreachable, or state failed to persist.
 * - {@see IllegalStateTransition}: caller misused an object's lifecycle (e.g., saving a state object twice
 *   without loading it in between).
 * - {@see ObjectCreationFailed}: an actor, state object, or callback handler could not be instantiated.
 * - {@see MalformedPayload}: the payload of a callback does not fit the class passed to `dataAs()`.
 * - {@see TaskCancelled}: cancelled because a sibling in its `Concurrent::all()` or `race()` group settled first.
 *   Let it propagate; it represents group cancellation rather than an error.
 *
 * Contract violations in caller arguments still throw standard SPL exceptions (`\InvalidArgumentException`, `\TypeError`).
 */
interface DaprThrowable extends \Throwable {}
