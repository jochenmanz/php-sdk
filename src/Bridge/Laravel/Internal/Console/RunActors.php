<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal\Console;

use Dapr\Actors\ActorWorker;
use Dapr\AppCallback\DaprAppHandler;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;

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
        {--concurrency= : Maximum number of concurrent actor turns}';

    /** @var string */
    protected $description = 'Host this app\'s Dapr actors, without a port of its own';

    public function handle(DaprAppHandler $app, LoggerInterface $logger): int
    {
        ActorWorker::fromOptions($app, $this->option('dispatch'), $this->option('concurrency'), $logger)->run();

        return self::SUCCESS;
    }
}
