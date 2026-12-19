<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

enum DeliveryStatus: string
{
    case SUCCESS = 'SUCCESS';

    case RETRY = 'RETRY';

    case DROP = 'DROP';
}
