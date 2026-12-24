<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal\Console;

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Laravel\Internal\FreshServices;
use Dapr\Bridge\Laravel\Internal\ReportingLogger;
use Dapr\Worker\Internal\WorkerLimits;
use Dapr\Worker\Internal\WorkerOptions;
use Illuminate\Console\Command;

/**
 * Receives the events of the app's topic subscriptions over streams until stopped.
 *
 * @internal
 */
final class RunTopics extends Command
{
    /** @var string */
    protected $signature = 'dapr:topics
        {--dispatch= : Pass events on to the web server at this URL instead of running in-process}
        {--concurrency= : Maximum number of concurrent events per topic}
        {--max-time= : Stop after this many seconds, once the work in progress is done}
        {--memory= : Stop when the process uses this many megabytes, once the work in progress is done}';

    /** @var string */
    protected $description = 'Receive the events of this app\'s Dapr topic subscriptions, without a port of its own';

    public function handle(DaprAppHandler $app, ReportingLogger $logger): int
    {
        new WorkerOptions(
            $this->option('dispatch'),
            $this->option('concurrency'),
            fn() => FreshServices::reset($this->laravel),
            WorkerLimits::inMegabytes($this->option('max-time'), $this->option('memory')),
        )->topicWorker($app, $logger)->run();

        return self::SUCCESS;
    }
}
