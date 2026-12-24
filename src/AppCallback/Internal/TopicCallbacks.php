<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\Internal\CallbackRoute;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\AppCallback\TopicEvent;
use Dapr\Exceptions\Internal\MalformedRequest;
use Dapr\Exceptions\TaskCancelled;
use Dapr\PubSub\CloudEvent;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Serves Dapr pub/sub callbacks: subscription discovery plus single and bulk deliveries.
 *
 * Invalid CloudEvent payloads return `DROP` (redelivery cannot fix them). Handler exceptions return `500` (or `RETRY`
 * for bulk entries) to trigger redelivery.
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
        private LoggerInterface $logger,
    ) {
        $this->discovery = array_map(
            static fn(TopicRegistration $topic): array => $topic->subscription->jsonSerialize(),
            $topics,
        );
    }

    /**
     * @throws InvalidArgumentException when a route is reserved, malformed or already taken
     */
    public function register(RouteTable $routes): void
    {
        foreach ($this->topics as $topic) {
            if ($topic->handler === null) {
                continue;
            }

            foreach ($topic->paths() as $path) {
                $routes->addUserRoute(
                    new CallbackRoute(['POST'], $path),
                    fn(ServerRequestInterface $request): ResponseInterface => $this->deliver($request, $topic),
                );
            }
        }
    }

    public function discover(): ResponseInterface
    {
        return JsonResponses::json($this->discovery);
    }

    /**
     * @throws CallbackFailed when the handler throws, resolves to an invalid handler, or returns an unexpected type
     * @throws MalformedRequest when a bulk delivery envelope is malformed and cannot be processed per entry
     */
    public function deliver(ServerRequestInterface $request, TopicRegistration $topic): ResponseInterface
    {
        return $topic->subscription->bulkSubscribe === null
            ? $this->deliverSingle($request, $topic)
            : $this->deliverBulk($request, $topic);
    }

    private function deliverSingle(ServerRequestInterface $request, TopicRegistration $topic): ResponseInterface
    {
        try {
            $cloudEvent = CloudEvent::fromArray(RequestBody::object($request));
        } catch (InvalidArgumentException|MalformedRequest $exception) {
            $this->logUndecodable($topic, $exception);

            return JsonResponses::json(['status' => DeliveryStatus::Drop->value]);
        }

        $event = new TopicEvent(
            $topic->subscription->pubsubName,
            $topic->subscription->topic,
            $cloudEvent,
            RequestHeaders::metadata($request),
        );

        try {
            $status = $topic->dispatch($this->resolver, $event);
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $exception) {
            throw new CallbackFailed($exception);
        }

        return JsonResponses::json(['status' => $status->value]);
    }

    private function deliverBulk(ServerRequestInterface $request, TopicRegistration $topic): ResponseInterface
    {
        // @mago-expect analysis:mixed-assignment — decoded JSON has no static type; it is checked below
        $entries = RequestBody::object($request)['entries'] ?? null;
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new MalformedRequest('Bulk delivery has no entries list');
        }

        // Validate every entry before running any handler: a 400 triggers redelivery of the whole batch.
        $entries = array_map(BulkEntry::fromJson(...), $entries);
        $headers = RequestHeaders::metadata($request);

        return JsonResponses::json([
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

            return ['entryId' => $entry->entryId, 'status' => DeliveryStatus::Drop->value];
        }

        $event = new TopicEvent(
            $subscription->pubsubName,
            $subscription->topic,
            $cloudEvent,
            [...$headers, ...$entry->metadata],
            $entry->entryId,
        );

        try {
            $status = $topic->dispatch($this->resolver, $event);
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $exception) {
            $this->logger->error('Topic handler failed for entry {entryId} of {pubsub}/{topic}: {message}', [
                'entryId' => $entry->entryId,
                'pubsub' => $subscription->pubsubName,
                'topic' => $subscription->topic,
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);
            $status = DeliveryStatus::Retry;
        }

        return ['entryId' => $entry->entryId, 'status' => $status->value];
    }

    private function logUndecodable(TopicRegistration $topic, Throwable $exception, ?string $entryId = null): void
    {
        $this->logger->error('Dropping an undecodable event on {pubsub}/{topic}: {message}', [
            'pubsub' => $topic->subscription->pubsubName,
            'topic' => $topic->subscription->topic,
            'entryId' => $entryId,
            'message' => $exception->getMessage(),
            'exception' => $exception,
        ]);
    }
}
