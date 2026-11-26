<?php

declare(strict_types=1);

namespace Dapr\Mocks;

use Dapr\Workflow\Proto;

/**
 * Stands in for the generated TaskHub stub, so the worker's own sidecar calls run without a native channel. It records
 * each call with its metadata and answers with scripted statuses and streams.
 */
class ScriptedSidecarClient extends Proto\TaskHubSidecarServiceClient
{
    /** @var list<array{string, mixed}> Each call's method name and the metadata it was sent with */
    public array $calls = [];

    /** @var list<Proto\ActivityResponse> */
    public array $activityResponses = [];

    /** @var list<mixed> Statuses for the next `Hello` calls; an exhausted list answers OK */
    public array $helloStatuses = [];

    /** @var list<mixed> Statuses for the next completion calls of either kind; an exhausted list answers OK */
    public array $completionStatuses = [];

    /** @var list<ScriptedWorkItemStream> Streams for the next `GetWorkItems` calls */
    public array $streams = [];

    /** Runs when `GetWorkItems` is called with no scripted stream left; the stream it then returns is empty. */
    public ?\Closure $whenStreamsRunOut = null;

    public static function create(): self
    {
        // The generated constructor opens a native channel.
        return new \ReflectionClass(self::class)->newInstanceWithoutConstructor();
    }

    /** @param array<string, list<string>> $metadata */
    public static function status(int $code, string $details = '', array $metadata = []): \stdClass
    {
        return (object) ['code' => $code, 'details' => $details, 'metadata' => $metadata];
    }

    /** @return list<string> */
    public function methods(): array
    {
        return array_map(static fn(array $call): string => $call[0], $this->calls);
    }

    #[\Override]
    public function Hello(\Google\Protobuf\GPBEmpty $argument, $metadata = [], $options = [])
    {
        $this->calls[] = ['Hello', $metadata];

        return new ScriptedUnaryCall(self::next($this->helloStatuses));
    }

    #[\Override]
    public function GetWorkItems(Proto\GetWorkItemsRequest $argument, $metadata = [], $options = [])
    {
        $this->calls[] = ['GetWorkItems', $metadata];
        if ($this->streams === [] && $this->whenStreamsRunOut !== null) {
            ($this->whenStreamsRunOut)();
        }

        return array_shift($this->streams) ?? new ScriptedWorkItemStream([], self::status(0));
    }

    #[\Override]
    public function CompleteWorkflowTask(Proto\WorkflowResponse $argument, $metadata = [], $options = [])
    {
        $this->calls[] = ['CompleteWorkflowTask', $metadata];

        return new ScriptedUnaryCall(self::next($this->completionStatuses));
    }

    #[\Override]
    public function CompleteActivityTask(Proto\ActivityResponse $argument, $metadata = [], $options = [])
    {
        $this->calls[] = ['CompleteActivityTask', $metadata];
        $this->activityResponses[] = $argument;

        return new ScriptedUnaryCall(self::next($this->completionStatuses));
    }

    /**
     * The next scripted status, which may itself be malformed (even null); OK once the script is exhausted.
     *
     * @param list<mixed> $statuses
     */
    private static function next(array &$statuses): mixed
    {
        return $statuses === [] ? self::status(0) : array_shift($statuses);
    }
}
