<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;

final class SymfonyRecordingJobHandler implements JobHandler
{
    /** @var list<JobEvent> */
    public array $received = [];

    #[\Override]
    public function handle(JobEvent $event): void
    {
        $this->received[] = $event;
    }
}
