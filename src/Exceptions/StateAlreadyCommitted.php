<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * A transactional state object was changed or committed again after `commit()`.
 */
final class StateAlreadyCommitted extends IllegalStateTransition {}
