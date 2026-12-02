<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * Implemented by every exception the SDK throws on purpose, so one `catch (DaprThrowable $e)` covers them all:
 *
 * - {@see DaprException} and its subclasses: the sidecar rejected a call, could not be reached, or state failed to
 *   save or delete. Worth retrying or reporting.
 * - {@see IllegalStateTransition}: the calling code used an object out of order, such as committing a transaction
 *   twice. A bug to fix, not to retry.
 * - {@see ObjectCreationFailed}: an actor, state or handler could not be built from its dependencies.
 * - {@see Http\HttpException}: an incoming sidecar callback was malformed, unknown or unauthorized.
 * - The workflow exceptions in `Dapr\Workflow\Runtime`. `ContinueAsNewException` is a signal, not a failure: a
 *   `catch (DaprThrowable)` in an orchestrator that does not mean to handle it must rethrow it.
 *
 * Arguments that break a method's documented contract still raise PHP's own `\InvalidArgumentException` or
 * `\TypeError`.
 */
interface DaprThrowable extends \Throwable {}
