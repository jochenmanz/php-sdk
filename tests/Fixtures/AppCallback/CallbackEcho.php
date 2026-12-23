<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

interface CallbackEcho
{
    public function echo(array $value): array;
}
