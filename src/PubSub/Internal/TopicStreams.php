<?php

declare(strict_types=1);

namespace Dapr\PubSub\Internal;

use Closure;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\Concurrency\Await;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Http2\Stream;
use Dapr\Worker\Internal\MessageQueue;
use Dapr\Worker\Internal\StreamSession;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Receives the events of all topics the app subscribes to, one stream per topic, and confirms each after the app has
 * handled it.
 *
 * @internal
 */
final class TopicStreams implements StreamSession
{
    private const string SUBSCRIBE = '/dapr.proto.runtime.v1.Dapr/SubscribeTopicEventsAlpha1';

    /** Seconds the sidecar gets to read the last confirmations. */
    private const float CLOSING_TIME = 5.0;

    /** Values of `TopicEventResponseStatus`. */
    private const array STATUSES = ['SUCCESS' => 0, 'RETRY' => 1, 'DROP' => 2];

    /** @var list<MessageQueue> */
    private array $queues = [];

    /**
     * @param RequestHandlerInterface $app serves the callbacks, such as {@see \Dapr\AppCallback\DaprAppHandler}
     * @param positive-int $concurrency max concurrent events per topic
     */
    public function __construct(
        private readonly RequestHandlerInterface $app,
        private readonly int $concurrency,
        private readonly LoggerInterface $logger,
    ) {}

    #[\Override]
    public function serve(Channel $channel, Closure $isRunning): void
    {
        $routes = TopicRoute::discover($this->app);
        if ($routes === []) {
            throw new DaprException('The app declares no subscriptions, so there is nothing to receive');
        }
        $channel->requireConcurrentStreams(count($routes));
        $streams = array_map(static fn(TopicRoute $route): Stream => self::subscribe($channel, $route), $routes);
        $this->queues = array_map(
            static fn(Stream $stream): MessageQueue => new MessageQueue($channel, $stream),
            $streams,
        );
        try {
            Concurrent::race(
                ...array_map(static fn(MessageQueue $queue): Closure => $queue->awaitEnd(...), $this->queues),
                ...[fn() => $this->receive($routes, $streams, $isRunning)],
            );
        } finally {
            $this->queues = [];
        }
        if (!$isRunning()) {
            Concurrent::all(...array_map(
                static fn(Stream $stream): Closure => static fn() => self::close($stream),
                $streams,
            ));
        }
    }

    #[\Override]
    public function release(): void
    {
        foreach ($this->queues as $queue) {
            $queue->release();
        }
    }

    #[\Override]
    public function isPermanent(DaprException $failure): bool
    {
        return false;
    }

    /**
     * @throws DaprException when the sidecar rejects the subscription
     */
    private static function subscribe(Channel $channel, TopicRoute $route): Stream
    {
        $stream = $channel->bidirectionalStream(self::SUBSCRIBE);
        $stream->send(Channel::encode(self::SUBSCRIBE, ['initial_request' => [
            'pubsub_name' => $route->pubsub,
            'topic' => $route->topic,
            'metadata' => $route->metadata,
            'dead_letter_topic' => $route->deadLetterTopic,
        ]]));

        return $stream;
    }

    /**
     * @param list<TopicRoute> $routes
     * @param list<Stream> $streams one per route
     * @param Closure(): bool $isRunning
     */
    private function receive(array $routes, array $streams, Closure $isRunning): void
    {
        $slots = [];
        foreach ($routes as $index => $route) {
            $queue = $this->queues[$index];
            $slot = fn() => $this->work($route, $streams[$index], $queue, $isRunning);
            $slots = [...$slots, ...array_fill(0, $this->concurrency, $slot)];
        }
        Concurrent::all(...$slots);
    }

    /**
     * @param Closure(): bool $isRunning
     */
    private function work(TopicRoute $route, Stream $stream, MessageQueue $queue, Closure $isRunning): void
    {
        $isWanted = static fn(): bool => $isRunning() && $queue->isOpen();
        while (($bytes = $queue->next($isWanted)) !== null) {
            $message = Channel::decode(self::SUBSCRIBE, $bytes);
            if (!array_key_exists('event_message', $message)) {
                $this->logger->info('Receiving events of {pubsub}/{topic}', [
                    'pubsub' => $route->pubsub,
                    'topic' => $route->topic,
                ]);
                continue;
            }
            /** @var array<string, mixed> $content */
            $content = $message['event_message'];
            $event = new StreamedEvent($route, $content);
            $status = $this->deliver($route, $event);
            if (!$queue->isOpen()) {
                return; // the broker redelivers what was not confirmed
            }
            $stream->send(Channel::encode(self::SUBSCRIBE, [
                'event_processed' => [
                    'id' => $event->id,
                    'status' => ['status' => self::STATUSES[$status->value]],
                ],
            ]));
        }
    }

    private function deliver(TopicRoute $route, StreamedEvent $event): DeliveryStatus
    {
        try {
            return Acknowledgment::of($this->app->handle($event->toRequest()));
        } catch (DaprException $failure) {
            $this->logger->error('The app did not handle an event of {pubsub}/{topic}: {message}', [
                'pubsub' => $route->pubsub,
                'topic' => $route->topic,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return DeliveryStatus::RETRY;
        }
    }

    /**
     * Half-closes the stream and waits until the sidecar has read everything, which it answers with an error status.
     */
    private static function close(Stream $stream): void
    {
        $stream->finish();
        try {
            Concurrent::race(
                static fn(): null => Await::polled($stream->ended()),
                static fn() => Concurrent::delay(self::CLOSING_TIME),
            );
        } catch (DaprException) { // @mago-expect lint:no-empty-catch-clause — the normal end of a half-closed stream
        }
    }
}
