<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;

final class FileLoggingJobHandler implements JobHandler
{
    #[\Override]
    public function handle(JobEvent $event): void
    {
        file_put_contents((string) getenv('DAPR_TEST_LOG'), $event->name . "\n", FILE_APPEND);
    }
}
