<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

enum DeliveryStatus: string
{
    case Success = 'SUCCESS';

    case Retry = 'RETRY';

    case Drop = 'DROP';
}
