<?php

declare(strict_types=1);

namespace Dapr\Client;

class DaprResponse
{
    public function __construct(
        public int $code = 0,
        public mixed $data = [],
        public array $headers = [],
    ) {}
}
