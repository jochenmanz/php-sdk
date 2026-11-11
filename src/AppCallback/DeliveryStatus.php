<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * What a topic handler tells the sidecar to do with an event.
 */
enum DeliveryStatus: string
{
    /** The event was handled. */
    case SUCCESS = 'SUCCESS';

    /** Deliver the event again later. */
    case RETRY = 'RETRY';

    /** Drop the event; the sidecar logs a warning and does not redeliver it. */
    case DROP = 'DROP';
}
