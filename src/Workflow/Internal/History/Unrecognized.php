<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * An event of a kind the executor does not act on, such as one from a newer sidecar. It still takes its place in
 * the history order, and it waits behind a suspension like any other event.
 *
 * @internal
 */
final readonly class Unrecognized implements HistoryEventData
{
    public function __construct(
        public string $type,
    ) {}
}
