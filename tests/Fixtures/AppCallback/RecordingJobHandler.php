<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;
use Throwable;

final class RecordingJobHandler implements JobHandler
{
    /** @var list<JobEvent> */
    public array $events = [];

    public function __construct(
        private readonly ?Throwable $failure = null,
    ) {}

    #[\Override]
    public function handle(JobEvent $event): void
    {
        $this->events[] = $event;

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
