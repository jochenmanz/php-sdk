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
 * Hosts the app's actors over a stream until stopped.
 *
 * @internal
 */
final class RunActors extends Command
{
    /** @var string */
    protected $signature = 'dapr:actors
        {--dispatch= : Pass calls on to the web server at this URL instead of running in-process}
        {--concurrency= : Maximum number of concurrent actor turns}
        {--max-time= : Stop after this many seconds, once the work in progress is done}
        {--memory= : Stop when the process uses this many megabytes, once the work in progress is done}';

    /** @var string */
    protected $description = 'Host this app\'s Dapr actors, without a port of its own';

    public function handle(DaprAppHandler $app, ReportingLogger $logger): int
    {
        new WorkerOptions(
            $this->option('dispatch'),
            $this->option('concurrency'),
            fn() => FreshServices::reset($this->laravel),
            WorkerLimits::inMegabytes($this->option('max-time'), $this->option('memory')),
        )->actorWorker($app, $logger)->run();

        return self::SUCCESS;
    }
}
