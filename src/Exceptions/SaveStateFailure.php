<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * State could not be saved; the previous exception holds the cause.
 */
class SaveStateFailure extends DaprException {}
