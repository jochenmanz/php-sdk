<?php

declare(strict_types=1);


namespace Dapr\State\Attributes;

use Attribute;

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
    public function __construct(
        public string $name,
        public string $consistency,
    ) {}
}
