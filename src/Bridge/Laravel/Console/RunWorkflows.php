<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Console;

use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowWorker;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;

/**
 * Serves the workflows and activities of `config/dapr.php` until it is stopped.
 */
final class RunWorkflows extends Command
{
    /** @var string */
    protected $signature = 'dapr:workflows
        {--dispatch= : Run the work in the web server at this URL instead of in this process}
        {--concurrency= : How many work items may be in progress at the same time}';

    /** @var string */
    protected $description = 'Serve the Dapr workflows and activities of this app';

    public function handle(Registry $registry, LoggerInterface $logger): int
    {
        WorkflowWorker::fromOptions($registry, $this->option('dispatch'), $this->option('concurrency'), $logger)->run();

        return self::SUCCESS;
    }
}
