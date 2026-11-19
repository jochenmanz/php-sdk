<?php

declare(strict_types=1);

namespace Dapr\Mocks;

/** A `GetWorkItems` stream that delivers the scripted work items and then ends with the scripted status. */
class ScriptedWorkItemStream extends \Grpc\ServerStreamingCall
{
    public bool $cancelled = false;

    /** @param list<\Dapr\Workflow\Proto\WorkItem> $items */
    public function __construct(
        private readonly array $items,
        private readonly mixed $status,
    ) {}

    #[\Override]
    public function responses()
    {
        return $this->items;
    }

    #[\Override]
    public function cancel(): void
    {
        $this->cancelled = true;
    }

    #[\Override]
    public function getStatus()
    {
        return $this->status;
    }
}
