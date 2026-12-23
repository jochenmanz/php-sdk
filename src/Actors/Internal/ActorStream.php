<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Channel;
use Dapr\Worker\Internal\MessageQueue;
use Dapr\Worker\Internal\StreamSession;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Registers the app's actor types on one stream and answers the calls that the sidecar sends over it.
 *
 * @internal
 */
final class ActorStream implements StreamSession
{
    private const string SUBSCRIBE = '/dapr.proto.runtime.v1.Dapr/SubscribeActorEventsAlpha1';

    /**
     * Seconds the sidecar gets to read the last answers. Short, because it keeps the stream open for as long as one of the
     * actors is activated, and calls that arrive in the meantime wait for the next worker.
     */
    private const float CLOSING_TIME = 0.5;

    private ?MessageQueue $queue = null;

    /**
     * @param RequestHandlerInterface $app serves the callbacks, such as {@see \Dapr\AppCallback\DaprAppHandler}
     * @param positive-int $concurrency max concurrent turns
     */
    public function __construct(
        private readonly RequestHandlerInterface $app,
        private readonly int $concurrency,
        private readonly LoggerInterface $logger,
    ) {}

    #[\Override]
    public function serve(Channel $channel, Closure $isRunning): void
    {
        $registration = ActorRegistration::of($this->app);
        $stream = $channel->bidirectionalStream(self::SUBSCRIBE);
        $stream->send(Channel::encode(self::SUBSCRIBE, ['initial_request' => $registration]));
        $queue = new MessageQueue($channel, $stream);
        $this->queue = $queue;
        try {
            $slot = fn() => $this->work($queue, $isRunning);
            Concurrent::race($queue->awaitEnd(...), fn() => Concurrent::all(...array_fill(
                0,
                $this->concurrency,
                $slot,
            )));
        } finally {
            $this->queue = null;
        }
        if (!$isRunning()) {
            $queue->finish(self::CLOSING_TIME);
        }
    }

    #[\Override]
    public function release(): void
    {
        $this->queue?->release();
    }

    #[\Override]
    public function isPermanent(DaprException $failure): bool
    {
        return false;
    }

    /**
     * @param Closure(): bool $isRunning
     */
    private function work(MessageQueue $queue, Closure $isRunning): void
    {
        $isWanted = static fn(): bool => $isRunning() && $queue->isOpen();
        while (($bytes = $queue->next($isWanted)) !== null) {
            /** @var array<string, array<string, mixed>> $message */
            $message = Channel::decode(self::SUBSCRIBE, $bytes);
            $call = StreamedCall::fromMessage($message);
            if ($call === null) {
                $this->logger->info('Hosting actors over a stream');
                continue;
            }
            $answer = $call->answer($this->respond($call));
            if ($queue->isOpen()) {
                $queue->send(Channel::encode(self::SUBSCRIBE, $answer));
            }
        }
    }

    private function respond(StreamedCall $call): ResponseInterface
    {
        try {
            return $this->app->handle($call->request);
        } catch (DaprException $failure) {
            $this->logger->error('The app did not handle a call to {path}: {message}', [
                'path' => $call->request->getUri()->getPath(),
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return new Response(502, [], $failure->getMessage());
        }
    }
}
