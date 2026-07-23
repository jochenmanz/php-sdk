<?php

declare(strict_types=1);


namespace Dapr\State;

use Dapr\consistency\Consistency;
use Dapr\consistency\StrongLastWrite;
use JetBrains\PhpStorm\Pure;

/**
 * Class StateItem
 * @package Dapr\State
 */
class StateItem
{
    #[Pure]
    public function __construct(
        public string $key,
        public mixed $value,
        public Consistency|null $consistency = null,
        public string|null $etag = null,
        public array $metadata = [],
    ) {
        if ($this->consistency === null) {
            $this->consistency = new StrongLastWrite();
        }
    }
}
