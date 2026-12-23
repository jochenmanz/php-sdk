<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * A transactional state object was used or mutated before `begin()` opened a transaction (writes made before `begin()`
 * bypass change tracking and would never be persisted).
 */
final class TransactionNotBegun extends IllegalStateTransition {}
