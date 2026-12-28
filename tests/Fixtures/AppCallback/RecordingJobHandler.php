<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;

final class RecordingJobHandler implements JobHandler
{
    /** @var list<JobEvent> */
    public array $events = [];

    #[\Override]
    public function handle(JobEvent $event): void
    {
        $this->events[] = $event;
    }
}
