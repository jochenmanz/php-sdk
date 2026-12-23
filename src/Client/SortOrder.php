<?php

declare(strict_types=1);

namespace Dapr\Client;

enum SortOrder: string
{
    case Ascending = 'ASC';
    case Descending = 'DESC';
}
