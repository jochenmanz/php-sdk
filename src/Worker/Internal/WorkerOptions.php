<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Closure;
use Dapr\Actors\ActorWorker;
use Dapr\PubSub\TopicWorker;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use InvalidArgumentException;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Options of the console commands that run a worker, and the workers they describe.
 *
 * @internal used by the framework bridges
 */
final readonly class WorkerOptions
{
    /** Seconds that work of a topic or workflow worker may overlap without a reset of the app's services. */
    private const float HOLD_AFTER = 10.0;

    /** The app's base URL, or null to run in-process. */
    private ?string $url;

    /** @var array{concurrency?: int} empty for the worker's default */
    private array $limit;

    /**
     * @param ?Closure(): mixed $reset gives the app fresh services after the work that this process has done itself
     *
     * @throws InvalidArgumentException when concurrency is not a number
     */
    public function __construct(
        mixed $dispatch,
        mixed $concurrency,
        private ?Closure $reset,
        private WorkerLimits $limits,
    ) {
        $this->url = is_string($dispatch) && $dispatch !== '' ? $dispatch : null;
        $limit = $concurrency === null ? null : filter_var($concurrency, FILTER_VALIDATE_INT);
        $this->limit = match ($limit) {
            false => throw new InvalidArgumentException('The concurrency must be a number'),
            null => [],
            default => ['concurrency' => $limit],
        };
    }

    /**
     * @throws InvalidArgumentException when concurrency is less than 1
     */
    public function actorWorker(RequestHandlerInterface $app, LoggerInterface $logger): ActorWorker
    {
        $worker = $this->url === null
            ? ActorWorker::inScope(new WorkScope($this->reset, $logger), $app, ...$this->limit, logger: $logger)
            : ActorWorker::dispatchingTo($this->url, ...$this->limit, logger: $logger);
        $worker->limit($this->limits);

        return $worker;
    }

    /**
     * @throws InvalidArgumentException when concurrency is less than 1
     */
    public function topicWorker(RequestHandlerInterface $app, LoggerInterface $logger): TopicWorker
    {
        $worker = $this->url === null
            ? TopicWorker::inScope(
                new WorkScope($this->reset, $logger, self::HOLD_AFTER),
                $app,
                ...$this->limit,
                logger: $logger,
            )
            : TopicWorker::dispatchingTo($this->url, ...$this->limit, logger: $logger);
        $worker->limit($this->limits);

        return $worker;
    }

    /**
     * @throws InvalidArgumentException when concurrency is less than 1
     */
    public function workflowWorker(Registry $registry, LoggerInterface $logger): WorkflowWorker
    {
        $worker = $this->url === null
            ? WorkflowWorker::inScope(
                new WorkScope($this->reset, $logger, self::HOLD_AFTER),
                $registry,
                ...$this->limit,
                logger: $logger,
            )
            : WorkflowWorker::dispatchingTo($this->url, ...$this->limit, logger: $logger);
        $worker->limit($this->limits);

        return $worker;
    }
}
