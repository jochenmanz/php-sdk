<?php

declare(strict_types=1);


namespace Dapr\Serialization\Attributes;

use Attribute;

/**
 * Class AlwaysObject
 *
 * Marks an array as always an object, even when empty
 *
 * @package Dapr\Serialization\Attributes
 */
#[Attribute(Attribute::TARGET_PROPERTY
| Attribute::TARGET_CLASS
| Attribute::TARGET_FUNCTION
| Attribute::TARGET_METHOD)]
class AlwaysObject
{
}
