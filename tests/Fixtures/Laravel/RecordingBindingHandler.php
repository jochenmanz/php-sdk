<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\InputBindingHandler;

final class RecordingBindingHandler implements InputBindingHandler
{
    /** @var list<BindingEvent> */
    public array $received = [];

    #[\Override]
    public function handle(BindingEvent $event): mixed
    {
        $this->received[] = $event;

        return null;
    }
}
