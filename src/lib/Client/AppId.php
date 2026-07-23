<?php

declare(strict_types=1);


namespace Dapr\Client;

/**
 * Class AppId
 * @package Dapr\Client
 */
class AppId
{
    public function __construct(
        public string $id,
        public string $namespace = '',
    ) {}

    public function getAddress(): string
    {
        return $this->namespace === '' ? $this->id : "{$this->id}.{$this->namespace}";
    }
}
