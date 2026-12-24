<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Internal\Console;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Symfony\Internal\FreshServices;
use Dapr\Worker\Internal\WorkerOptions;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Hosts the app's actors over a stream until stopped.
 */
#[AsCommand('dapr:actors', 'Host this app\'s Dapr actors, without a port of its own')]
/**
 * @internal
 */
final class RunActors extends Command
{
    public function __construct(
        private readonly DaprAppHandler $app,
        private readonly LoggerInterface $logger,
        private readonly FreshServices $services,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        LimitOptions::addTo($this);
        $this->addOption(
            'dispatch',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Pass calls on to the web server at this URL instead of running in-process',
        )->addOption(
            'concurrency',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Maximum number of concurrent actor turns',
        );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        new WorkerOptions(
            $input->getOption('dispatch'),
            $input->getOption('concurrency'),
            $this->services->reset(...),
            LimitOptions::of($input),
        )->actorWorker($this->app, $this->logger)->run();

        return self::SUCCESS;
    }
}
