<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * What a history event says. The variants are the complete set `RecordedHistory` folds: the executor reads no other
 * kind of event, and an event it does not know arrives as `Unrecognized`.
 *
 * @internal
 */
interface HistoryEventData {}
