<?php

declare(strict_types=1);

namespace Dapr\Consistency;

/**
 * Class StrongFirstWrite
 * @package Dapr\Consistency
 * @codeCoverageIgnore Trivial
 */
class StrongFirstWrite extends Consistency
{
    #[\Override]
    public static function instance(): StrongFirstWrite
    {
        static $instance;
        return $instance ??= new StrongFirstWrite();
    }

    #[\Override]
    public function getConsistency(): string
    {
        return self::STRONG;
    }

    #[\Override]
    public function getConcurrency(): string
    {
        return self::FIRST_WRITE;
    }
}
