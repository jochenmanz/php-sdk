<?php

declare(strict_types=1);


namespace Dapr\consistency;

/**
 * Class EventualLastWrite
 * @package Dapr\consistency
 * @codeCoverageIgnore Trivial
 */
class EventualLastWrite extends Consistency
{
    #[\Override]
    public static function instance(): EventualLastWrite
    {
        static $instance;
        return $instance ??= new EventualLastWrite();
    }

    #[\Override]
    public function getConsistency(): string
    {
        return self::EVENTUAL;
    }

    #[\Override]
    public function getConcurrency(): string
    {
        return self::LAST_WRITE;
    }
}
