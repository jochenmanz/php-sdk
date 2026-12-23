<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * A state key could not be deleted; the previous exception holds the cause.
 */
final class DeleteStateFailure extends DaprException {}
