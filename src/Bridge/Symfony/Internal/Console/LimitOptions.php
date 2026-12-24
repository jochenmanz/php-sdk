<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Internal\Console;

use Dapr\Worker\Internal\WorkerLimits;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * The limits of a worker command, named as those of `messenger:consume`.
 *
 * @internal
 */
final class LimitOptions
{
    private function __construct() {}

    public static function addTo(Command $command): void
    {
        $command->addOption(
            'time-limit',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Stop after this many seconds, once the work in progress is done',
        )->addOption(
            'memory-limit',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Stop when the process uses this much memory (for example 128M), once the work in progress is done',
        );
    }

    /**
     * @throws \InvalidArgumentException when a limit is not a number
     */
    public static function of(InputInterface $input): WorkerLimits
    {
        return WorkerLimits::of($input->getOption('time-limit'), $input->getOption('memory-limit'));
    }
}
