<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Console;

use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowWorker;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Serves the workflows and activities of the `dapr` configuration until it is stopped.
 */
#[AsCommand('dapr:workflows', 'Serve the Dapr workflows and activities of this app')]
final class RunWorkflows extends Command
{
    public function __construct(
        private readonly Registry $registry,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption(
            'dispatch',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Run the work in the web server at this URL instead of in this process',
        )->addOption(
            'concurrency',
            mode: InputOption::VALUE_REQUIRED,
            description: 'How many work items may be in progress at the same time',
        );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        WorkflowWorker::fromOptions(
            $this->registry,
            $input->getOption('dispatch'),
            $input->getOption('concurrency'),
            $this->logger,
        )->run();

        return self::SUCCESS;
    }
}
