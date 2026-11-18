<?php

declare(strict_types=1);

namespace Dapr\PubSub;

enum SubscriptionPhase
{
    case Open;
    case Processing;
    case StopRequested;
    case Closed;
}
