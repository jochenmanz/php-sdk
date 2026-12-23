<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

final class AppFormController
{
    public function __invoke(): string
    {
        return 'saved';
    }
}
