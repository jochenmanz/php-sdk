<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * A transactional state was used before `begin()` opened it, or was written to before `begin()`, where the write
 * would never have been persisted.
 */
class TransactionNotBegun extends IllegalStateTransition {}
