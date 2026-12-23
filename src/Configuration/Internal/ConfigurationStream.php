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
 * Receives the changes of a configuration store over one stream, and compares its values with the applied ones from time
 * to time.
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
            $isWanted = static fn(): bool => $isRunning() && $queue->isOpen();
            $first = $queue->next($isWanted);
            if ($first !== null) {
                // The end of the stream must not cancel a callback, so receive() notices it between two updates.
                Concurrent::race(
                    fn() => $this->receive($queue, $first, $isRunning, $isWanted),
                    fn(): never => $this->remind($queue),
                );
            }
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

    private function remind(MessageQueue $queue): never
    {
        $seconds = min(self::SETTLING, $this->compareEvery);
        while (true) {
            Concurrent::delay($seconds);
            $this->isComparisonDue = true;
            $queue->release();
            $seconds = $this->compareEvery;
        }
    }

    /**
     * @param string $first the message that confirms the subscription
     * @param Closure(): bool $isRunning
     * @param Closure(): bool $isWanted
     */
    private function receive(MessageQueue $queue, string $first, Closure $isRunning, Closure $isWanted): void
    {
        $this->isComparisonDue = true;
        $bytes = $first;
        while (true) {
            $items = [];
            if ($bytes !== null) {
                /** @var array{id: string, items: array<string, array{value: string, version: string, metadata: array<string, string>}>} $message */
                $message = Channel::decode(self::SUBSCRIBE, $bytes);
                $this->subscriptionId = $message['id'];
                $items = $message['items'];
            }
            if ($this->takeComparison()) {
                $this->compare($isRunning);
            }
            if ($items !== []) {
                $this->apply(...self::changes($items));
            }
            if (!$isWanted()) {
                return;
            }
            $bytes = $queue->next($isWanted); // null at the end, or when a comparison is due
        }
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
     * @param Closure(): bool $isRunning
     */
    private function compare(Closure $isRunning): void
    {
        $current = $this->current($isRunning);
        if ($current !== null) {
            $deleted = array_keys(array_diff_key($this->applied ?? [], $current));
            $this->apply($current, array_map(strval(...), $deleted));
        }
    }

    /**
     * @param Closure(): bool $isRunning
     *
     * @return array<string, ConfigurationItem>|null null when the worker was stopped meanwhile
     */
    private function current(Closure $isRunning): ?array
    {
        // Postgres would read this one, which only its subscriptions need, as a condition that no row meets.
        $metadata = array_filter(
            $this->request['metadata'],
            static fn(string $name): bool => strcasecmp($name, 'pgNotifyChannel') !== 0,
            ARRAY_FILTER_USE_KEY,
        );

        return Concurrent::race(
            fn(): array => $this->configuration->get($this->request['store_name'], $this->request['keys'], $metadata),
            static function () use ($isRunning): null {
                while ($isRunning()) {
                    Concurrent::delay(self::PAUSE);
                }

                return null;
            },
        );
    }

    /**
     * @param array<string, array{value: string, version: string, metadata: array<string, string>}> $items
     *
     * @return array{array<string, ConfigurationItem>, list<string>} current values and deleted keys
     */
    private static function changes(array $items): array
    {
        // The Redis store reports a deleted key as an empty item.
        $deleted = array_filter(
            $items,
            static fn(array $item): bool => (
                $item['value'] === ''
                && $item['version'] === ''
                && $item['metadata'] === []
            ),
        );

        return [
            ConfigurationItem::listFromArray(array_diff_key($items, $deleted)),
            array_map(strval(...), array_keys($deleted)),
        ];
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
