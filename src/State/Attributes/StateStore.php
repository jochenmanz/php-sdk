<?php

declare(strict_types=1);

namespace Dapr\State\Attributes;

use Attribute;
use Dapr\Consistency\Consistency;

/**
 * Class StateStore
 *
 * Provides the name of a state store to store an object in
 *
 * @package Dapr\State\Attributes
 */
#[Attribute(Attribute::TARGET_CLASS)]
class StateStore
{
    /**
     * @param string $name The state store name
     * @param string $consistency The consistency level (Consistency backed enum value)
     */
    public function __construct(
        public string $name,
        public string $consistency = '',
    ) {}

    public function defaultConsistency(): ?Consistency
    {
        return $this->consistency !== '' ? Consistency::from($this->consistency) : null;
    }
}
