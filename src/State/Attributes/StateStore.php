<?php

declare(strict_types=1);

namespace Dapr\State\Attributes;

use Attribute;
use Dapr\Consistency\Consistency;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class StateStore
{
    /**
     * @param ?Consistency $consistency for writes that name none; the default of the store when omitted
     */
    public function __construct(
        public string $name,
        public ?Consistency $consistency = null,
    ) {}
}
