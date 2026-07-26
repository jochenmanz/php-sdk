<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * Trait HttpTokenTrait
 * @package Dapr\Client
 */
trait HttpTokenTrait
{
    private function getAppToken(): string|null
    {
        return getenv('APP_API_TOKEN') ?: null;
    }

    private function getDaprToken(): string|null
    {
        return getenv('DAPR_API_TOKEN') ?: null;
    }
}
