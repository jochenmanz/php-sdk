<?php

declare(strict_types=1);

namespace Dapr\Configuration\Internal;

use Closure;
use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Client\ConfigurationItem;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Grpc\Internal\Channel;
use Dapr\Worker\Internal\MessageQueue;
use Dapr\Worker\Internal\StreamSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Learns over one stream which keys of a configuration store have changed, and reads their values from the store. From time
 * to time it compares the whole store with the applied values.
 *
 * The comparison is needed because an open stream does not prove that Dapr is watching the store: some components
 * subscribe after they have confirmed it, and a subscription can end while the stream stays open.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per state of the stream and kind of change
// @mago-expect lint:too-many-methods — one per step from a message to the callback
final class ConfigurationStream implements StreamSession
{
    private const string SUBSCRIBE = '/dapr.proto.runtime.v1.Dapr/SubscribeConfiguration';

    /** Seconds until the first comparison, for changes made before the component had subscribed. */
    private const float SETTLING = 2.0;

    /** Seconds between two looks at the clock and the connection. */
    private const float LOOK = 0.25;

    /** Seconds between two looks at a stop request while a read is under way. */
    private const float PAUSE = 0.05;

    private ?MessageQueue $queue = null;

    /** @var array<string, ConfigurationItem>|null what the callback has applied; null before the first update */
    private ?array $applied = null;

    private bool $isComparisonDue = false;

    private string $subscriptionId = '';

    /**
     * @param array{store_name: string, keys: list<string>, metadata: array<string, string>} $request
     * @param Closure(ConfigurationUpdate): mixed $onUpdate
     * @param float $compareEvery seconds between two comparisons
     */
    public function __construct(
        private readonly array $request,
        private readonly Closure $onUpdate,
        private readonly ConfigurationHandler $configuration,
        private readonly LoggerInterface $logger,
        private readonly float $compareEvery = 60.0,
    ) {}

    #[\Override]
    public function serve(Channel $channel, Closure $isRunning): void
    {
        $queue = new MessageQueue($channel, $channel->serverStream(self::SUBSCRIBE, $this->request));
        $this->queue = $queue;
        try {
            // The end of the stream must not cancel a callback, so receive() notices it between two updates.
            Concurrent::race(fn() => $this->receive($queue, $isRunning), fn(): never => $this->remind($queue));
            if (!$queue->isOpen()) {
                $queue->awaitEnd();
            }
        } finally {
            $this->queue = null;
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
     * Wakes receive() when a comparison is due, and when the sidecar starts to drain.
     */
    private function remind(MessageQueue $queue): never
    {
        $next = self::now() + min(self::SETTLING, $this->compareEvery);
        while (true) {
            Concurrent::delay(min(self::LOOK, $this->compareEvery));
            $this->isComparisonDue = $this->isComparisonDue || self::now() >= $next;
            if (self::now() >= $next) {
                $next = self::now() + $this->compareEvery;
            }
            if ($this->isComparisonDue || !$queue->isOpen()) {
                $queue->release();
            }
        }
    }

    /**
     * @param Closure(): bool $isRunning
     */
    private function receive(MessageQueue $queue, Closure $isRunning): void
    {
        $isWanted = static fn(): bool => $isRunning() && $queue->isOpen();
        $isSubscribed = false;
        while ($isWanted()) {
            $bytes = $queue->next($isWanted); // null at the end, or when a comparison is due
            $keys = [];
            if ($bytes !== null) {
                /** @var array{id: string, items: array<string, array<string, mixed>>} $message */
                $message = Channel::decode(self::SUBSCRIBE, $bytes);
                $this->subscriptionId = $message['id'];
                $keys = array_map(strval(...), array_keys($message['items']));
            }
            if (!$isSubscribed) {
                // The first message confirms the subscription. Before that, a change could be missed.
                $isSubscribed = $bytes !== null;
                $this->isComparisonDue = $isSubscribed;
            }
            if ($this->takeComparison()) {
                $this->compare($this->request['keys'], array_keys($this->applied ?? []), $isRunning);
            } elseif ($keys !== []) {
                // Only the store tells the current value: a change may have waited here while a newer one was read.
                $this->compare($keys, $keys, $isRunning);
            }
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Whether a comparison is due. It then counts as done.
     */
    private function takeComparison(): bool
    {
        $isDue = $this->isComparisonDue;
        $this->isComparisonDue = false;

        return $isDue;
    }

    /**
     * Applies what the store has and the callback does not know yet, including deletions.
     *
     * @param list<string> $keys keys to read; none for the whole store
     * @param list<array-key> $expected keys that are deleted if the store does not have them
     * @param Closure(): bool $isRunning
     */
    private function compare(array $keys, array $expected, Closure $isRunning): void
    {
        $current = $this->current($keys, $isRunning);
        if ($current !== null) {
            $deleted = array_filter($expected, static fn(int|string $key): bool => !array_key_exists($key, $current));
            $this->apply($current, array_values(array_map(strval(...), $deleted)));
        }
    }

    /**
     * @param list<string> $keys
     * @param Closure(): bool $isRunning
     *
     * @return array<string, ConfigurationItem>|null null when the worker was stopped meanwhile
     */
    private function current(array $keys, Closure $isRunning): ?array
    {
        // Postgres would read this one, which only its subscriptions need, as a condition that no row meets.
        $metadata = array_filter(
            $this->request['metadata'],
            static fn(string $name): bool => strcasecmp($name, 'pgNotifyChannel') !== 0,
            ARRAY_FILTER_USE_KEY,
        );

        return Concurrent::race(
            fn(): array => $this->configuration->get($this->request['store_name'], $keys, $metadata),
            static function () use ($isRunning): null {
                while ($isRunning()) {
                    Concurrent::delay(self::PAUSE);
                }

                return null;
            },
        );
    }

    /**
     * Calls the callback with what it does not know yet. Only an update that it has taken counts as applied, so the next
     * comparison repeats one that failed.
     *
     * @param array<string, ConfigurationItem> $items
     * @param list<string> $deletedKeys
     */
    private function apply(array $items, array $deletedKeys): void
    {
        $applied = $this->applied ?? [];
        $items = array_filter(
            $items,
            static fn(ConfigurationItem $item, int|string $key): bool => (
                !array_key_exists($key, $applied)
                || $applied[$key]->value !== $item->value
                || $applied[$key]->version !== $item->version
            ),
            ARRAY_FILTER_USE_BOTH,
        );
        $deletedKeys = array_values(array_filter($deletedKeys, static fn(string $key): bool => array_key_exists(
            $key,
            $applied,
        )));
        if ($this->applied !== null && $items === [] && $deletedKeys === []) {
            return;
        }
        $store = $this->request['store_name'];
        try {
            ($this->onUpdate)(new ConfigurationUpdate($store, $this->subscriptionId, $items, $deletedKeys));
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('Configuration update of store {store} failed: {message}', [
                'store' => $store,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return;
        }
        // Not merged with the spread operator, which would renumber keys such as "7"
        $this->applied = array_diff_key($items + $applied, array_flip($deletedKeys));
    }
}
