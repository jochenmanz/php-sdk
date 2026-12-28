<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\InputBindingHandler;

final class RecordingBindingHandler implements InputBindingHandler
{
    /** @var list<BindingEvent> */
    public array $events = [];

    public function __construct(
        private readonly mixed $result = null,
    ) {}

    #[\Override]
    public function handle(BindingEvent $event): mixed
    {
        $this->events[] = $event;

        return $this->result;
    }
}
