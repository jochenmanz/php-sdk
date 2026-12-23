<?php

declare(strict_types=1);

namespace Dapr\State\Attributes;

use Attribute;
use Dapr\Consistency\Consistency;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class StateStore
{
    public function __construct(
        public string $name,
        public string $consistency = '',
    ) {}

    public function defaultConsistency(): ?Consistency
    {
        return $this->consistency !== '' ? Consistency::from($this->consistency) : null;
    }
}
