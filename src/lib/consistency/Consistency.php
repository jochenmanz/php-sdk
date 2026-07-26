<?php

declare(strict_types=1);

namespace Dapr\Consistency;

/**
 * Class Consistency
 *
 * Abstract base class
 *
 * @package Dapr\Consistency
 */
abstract class Consistency
{
    protected const string EVENTUAL = 'eventual';
    protected const string STRONG = 'strong';
    protected const string FIRST_WRITE = 'first-write';
    protected const string LAST_WRITE = 'last-write';

    /**
     * Get the consistency string setting
     *
     * @return string
     */
    abstract public function getConsistency(): string;

    abstract public function getConcurrency(): string;

    abstract public static function instance(): Consistency;
}
