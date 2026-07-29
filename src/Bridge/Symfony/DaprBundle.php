<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class DaprBundle extends AbstractBundle
{
    protected string $extensionAlias = 'dapr';
}
