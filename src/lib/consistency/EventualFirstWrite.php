<?php

declare(strict_types=1);


namespace Dapr\consistency;

/**
 * Class EventualFirstWrite
 *
 * @package Dapr\consistency
 * @codeCoverageIgnore Trivial
 */
class EventualFirstWrite extends Consistency
{
    #[\Override]
    public static function instance(): EventualFirstWrite
    {
        static $instance;
        return $instance ??= new EventualFirstWrite();
    }

    #[\Override]
    public function getConsistency(): string
    {
        return self::EVENTUAL;
    }

    #[\Override]
    public function getConcurrency(): string
    {
        return self::FIRST_WRITE;
    }
}
