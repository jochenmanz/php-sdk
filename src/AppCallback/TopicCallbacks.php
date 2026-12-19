<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\Exceptions\TaskCancelled;
use Dapr\PubSub\CloudEvent;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The pub/sub callbacks of the Dapr sidecar: subscription discovery, single deliveries and bulk deliveries.
 *
 * A body that is not a CloudEvent cannot be fixed by redelivery, so it answers `DROP`. A handler that throws answers
 * `500` (a bulk entry answers `RETRY`), so the sidecar redelivers.
 *
 * @internal
 */
final readonly class TopicCallbacks
{
    /** @var list<array<string, mixed>> */
    private array $discovery;

    /**
     * @param list<TopicRegistration> $topics
     */
    public function __construct(
        private array $topics,
        private HandlerResolver $resolver,
        private JsonResponses $responses,
        private LoggerInterface $logger,
    ) {
        $this->discovery = array_map(
            static fn(TopicRegistration $topic): array => $topic->subscription->jsonSerialize(),
            $topics,
        );
    }

    /**
     * Adds the delivery routes of every subscription that has a handler: its route and each routing rule's path.
     *
     * @throws InvalidArgumentException when a route is reserved, malformed or already taken
     */
    public function register(RouteTable $routes): void
    {
        foreach ($this->topics as $topic) {
            if ($topic->handler === null) {
                continue;
            }

            foreach ($topic->subscription->paths() as $path) {
                $routes->addUserRoute(
                    new CallbackRoute(['POST'], $path),
                    fn(ServerRequestInterface $request): ResponseInterface => $this->deliver($request, $topic),
                );
            }
        }
    }

    public function discover(): ResponseInterface
    {
        return $this->responses->json($this->discovery);
    }

    /**
     * @throws CallbackFailed when the handler throws, resolves to nothing usable or returns something else than a status
     * @throws MalformedRequest when a bulk envelope cannot be answered entry by entry
     */
    public function deliver(ServerRequestInterface $request, TopicRegistration $topic): ResponseInterface
    {
        return $topic->subscription->bulkSubscribe?->enabled === true
            ? $this->deliverBulk($request, $topic)
            : $this->deliverSingle($request, $topic);
    }

    private function deliverSingle(ServerRequestInterface $request, TopicRegistration $topic): ResponseInterface
    {
        try {
            $cloudEvent = CloudEvent::fromArray(RequestBody::object($request));
        } catch (InvalidArgumentException|MalformedRequest $exception) {
            $this->logUndecodable($topic, $exception);

            return $this->responses->json(['status' => DeliveryStatus::DROP->value]);
        }

        $event = new TopicEvent(
            $topic->subscription->pubsubname,
            $topic->subscription->topic,
            $cloudEvent,
            RequestHeaders::metadata($request),
        );

        try {
            $status = $topic->dispatch($this->resolver, $event);
        } catch (TaskCancelled $cancelled) {
            // The caller's own decision, not a failure of the callback: it passes through unchanged
            throw $cancelled;
        } catch (Throwable $exception) {
            throw new CallbackFailed($exception);
        }

        return $this->responses->json(['status' => $status->value]);
    }

    private function deliverBulk(ServerRequestInterface $request, TopicRegistration $topic): ResponseInterface
    {
        // @mago-expect analysis:mixed-assignment — decoded JSON has no static type; it is checked below
        $entries = RequestBody::object($request)['entries'] ?? null;
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new MalformedRequest('Bulk delivery has no entries list');
        }

        // Validate every entry before any handler runs: a 400 makes the sidecar redeliver the whole batch, so no
        // entry may have been handled by then.
        $entries = array_map(BulkEntry::fromJson(...), $entries);
        $headers = RequestHeaders::metadata($request);

        return $this->responses->json([
            'statuses' => array_map(fn(BulkEntry $entry): array => $this->deliverEntry(
                $topic,
                $headers,
                $entry,
            ), $entries),
        ]);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{entryId: string, status: string}
     */
    private function deliverEntry(TopicRegistration $topic, array $headers, BulkEntry $entry): array
    {
        $subscription = $topic->subscription;
        try {
            $cloudEvent = TopicPayloads::entryEvent($subscription, $entry);
        } catch (InvalidArgumentException $exception) {
            $this->logUndecodable($topic, $exception, $entry->entryId);

            return ['entryId' => $entry->entryId, 'status' => DeliveryStatus::DROP->value];
        }

        $event = new TopicEvent(
            $subscription->pubsubname,
            $subscription->topic,
            $cloudEvent,
            [...$headers, ...$entry->metadata],
            $entry->entryId,
        );

        try {
            $status = $topic->dispatch($this->resolver, $event);
        } catch (TaskCancelled $cancelled) {
            // The caller's own decision, not a failure of the callback: it passes through unchanged
            throw $cancelled;
        } catch (Throwable $exception) {
            $this->logger->error('Topic handler failed for entry {entryId} of {pubsub}/{topic}: {message}', [
                'entryId' => $entry->entryId,
                'pubsub' => $subscription->pubsubname,
                'topic' => $subscription->topic,
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);
            $status = DeliveryStatus::RETRY;
        }

        return ['entryId' => $entry->entryId, 'status' => $status->value];
    }

    private function logUndecodable(TopicRegistration $topic, Throwable $exception, ?string $entryId = null): void
    {
        $this->logger->error('Dropping an undecodable event of {pubsub}/{topic}: {message}', [
            'pubsub' => $topic->subscription->pubsubname,
            'topic' => $topic->subscription->topic,
            'entryId' => $entryId,
            'message' => $exception->getMessage(),
            'exception' => $exception,
        ]);
    }
}
