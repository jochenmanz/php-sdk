<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Internal\Console;

use Dapr\Bridge\Symfony\Internal\FreshServices;
use Dapr\Worker\Internal\WorkerOptions;
use Dapr\Workflow\Registry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the workflows and activities configured under `dapr` until stopped.
 */
#[AsCommand('dapr:workflows', 'Run the Dapr workflows and activities for this app')]
/**
 * @internal
 */
final class RunWorkflows extends Command
{
    public function __construct(
        private readonly Registry $registry,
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
            description: 'Dispatch work items to the web server at this URL instead of running in-process',
        )->addOption(
            'concurrency',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Maximum number of concurrent work items',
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
        )->workflowWorker($this->registry, $this->logger)->run();

        return self::SUCCESS;
    }
}
