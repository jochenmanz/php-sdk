<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Grpc\Internal\Channel;
use Dapr\Worker\Internal\MessageQueue;
use Dapr\Worker\Internal\StreamSession;
use Dapr\Worker\Internal\WorkScope;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Registers the app's actor types on one stream and answers the calls that the sidecar sends over it.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per way a call or the stream can end
final class ActorStream implements StreamSession
{
    private const string SUBSCRIBE = '/dapr.proto.runtime.v1.Dapr/SubscribeActorEventsAlpha1';

    /**
     * Seconds the sidecar gets to read the last answers. Short, because it keeps the stream open for as long as one of the
     * actors is activated, and calls that arrive in the meantime wait for the next worker.
     */
    private const float CLOSING_TIME = 0.5;

    /** Seconds after a stop during which calls are still served, because a running turn may depend on them. */
    private const float NESTED_CALLS = 10.0;

    private ?MessageQueue $queue = null;

    /** Turns that are running. */
    private int $turns = 0;

    private ?float $stoppedAt = null;

    /**
     * @param RequestHandlerInterface $app serves the callbacks, such as {@see DaprAppHandler}
     * @param positive-int $concurrency max concurrent turns
     * @param float $closingTime seconds the sidecar gets to read the last answers
     */
    public function __construct(
        private readonly RequestHandlerInterface $app,
        private readonly int $concurrency,
        private readonly LoggerInterface $logger,
        private readonly float $closingTime = self::CLOSING_TIME,
        private readonly WorkScope $scope = new WorkScope(),
    ) {}

    #[\Override]
    public function serve(Channel $channel, Closure $isRunning): void
    {
        $registration = ActorRegistration::of($this->app);
        $stream = $channel->bidirectionalStream(self::SUBSCRIBE);
        $stream->send(Channel::encode(self::SUBSCRIBE, ['initial_request' => $registration]));
        $queue = new MessageQueue($channel, $stream);
        $this->queue = $queue;
        $this->turns = 0;
        $this->stoppedAt = null;
        // While a turn runs, further calls have to be read even after a stop: the turn may be waiting for one of them.
        $isWanted = fn(): bool => $queue->canAnswer() && ($this->turns > 0 || $isRunning() && $queue->isOpen());
        try {
            Concurrent::race(
                $queue->awaitStreamEnd(...),
                $queue->releaseWhenDraining(...),
                fn() => Concurrent::all(...array_fill(0, $this->concurrency, fn() => $this->work(
                    $queue,
                    $isWanted,
                    $isRunning,
                ))),
            );
            if ($queue->canAnswer()) {
                $queue->finish($this->closingTime);
            }
        } finally {
            $this->queue = null;
            // The sidecar forgets the actors along with the stream.
            if ($this->app instanceof DaprAppHandler) {
                $this->app->deactivateActors();
            }
        }
    }

    #[\Override]
    public function release(): void
    {
        $this->stoppedAt ??= hrtime(true) / 1e9;
        // Slots that wait for a nested call must not be woken before the last turn has ended.
        if ($this->turns === 0) {
            $this->queue?->release();
        }
    }

    #[\Override]
    public function isPermanent(DaprException $failure): bool
    {
        return false;
    }

    /**
     * @param Closure(): bool $isWanted whether another call is to be read
     * @param Closure(): bool $isRunning
     */
    private function work(MessageQueue $queue, Closure $isWanted, Closure $isRunning): void
    {
        while ($isWanted()) {
            $bytes = $queue->next($isWanted);
            if ($bytes === null) {
                continue; // released: the condition of the loop tells whether to go on
            }
            /** @var array<string, array<string, mixed>> $message */
            $message = Channel::decode(self::SUBSCRIBE, $bytes);
            $call = StreamedCall::fromMessage($message);
            if ($call === null) {
                $this->logger->info('Hosting actors over a stream');
                continue;
            }
            $this->turns++;
            try {
                $answer = $this->isTooLate()
                    ? $call->answer(new Response(503, [], 'The actor worker is stopping'))
                    : $this->scope->run(fn(): array => $this->run($call));
            } finally {
                $this->turns--;
            }
            if ($queue->canAnswer()) {
                $queue->send(Channel::encode(self::SUBSCRIBE, $answer));
            }
            if ($this->turns === 0 && !($isRunning() && $queue->isOpen())) {
                $queue->release();
            }
        }
    }

    private function isTooLate(): bool
    {
        return $this->stoppedAt !== null && ((hrtime(true) / 1e9) - $this->stoppedAt) > self::NESTED_CALLS;
    }

    /**
     * Any failure concerns only this call: it must not end the worker, and with it the turns of all other actors.
     *
     * @return array<string, array<string, mixed>> the answer to send
     */
    private function run(StreamedCall $call): array
    {
        try {
            return $call->answer($this->app->handle($call->toRequest()));
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('The app did not handle {call}: {message}', [
                'call' => $call->describe(),
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return $call->answer(
                new Response($failure instanceof DaprException ? 502 : 500, [], $failure->getMessage()),
            );
        }
    }
}
