<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal\Console;

use Dapr\Bridge\Laravel\Internal\FreshServices;
use Dapr\Bridge\Laravel\Internal\ReportingLogger;
use Dapr\Worker\Internal\WorkerLimits;
use Dapr\Worker\Internal\WorkerOptions;
use Dapr\Workflow\Registry;
use Illuminate\Console\Command;

/**
 * Runs the workflows and activities configured in `config/dapr.php` until stopped.
 *
 * @internal
 */
final class RunWorkflows extends Command
{
    /** @var string */
    protected $signature = 'dapr:workflows
        {--dispatch= : Dispatch work items to the web server at this URL instead of running in-process}
        {--concurrency= : Maximum number of concurrent work items}
        {--max-time= : Stop after this many seconds, once the work in progress is done}
        {--memory= : Stop when the process uses this many megabytes, once the work in progress is done}';

    /** @var string */
    protected $description = 'Run the Dapr workflows and activities for this app';

    public function handle(Registry $registry, ReportingLogger $logger): int
    {
        new WorkerOptions(
            $this->option('dispatch'),
            $this->option('concurrency'),
            fn() => FreshServices::reset($this->laravel),
            WorkerLimits::inMegabytes($this->option('max-time'), $this->option('memory')),
        )->workflowWorker($registry, $logger)->run();

        return self::SUCCESS;
    }
}
