<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/**
 * How much of its history a workflow shares with an activity or child workflow that it calls.
 */
enum HistoryPropagation: int
{
    /** Only what this workflow has recorded itself. */
    case OwnHistory = 1;

    /** Also what this workflow has received from its own caller. */
    case Lineage = 2;
}
