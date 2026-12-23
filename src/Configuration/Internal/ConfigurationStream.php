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
 * Receives the changes of a configuration store over one stream.
 *
 * @internal
 */
final class ConfigurationStream implements StreamSession
{
    private const string SUBSCRIBE = '/dapr.proto.runtime.v1.Dapr/SubscribeConfiguration';

    private ?MessageQueue $queue = null;

    /** @var array<string, true> keys that have a value, to notice deletions missed while disconnected */
    private array $known = [];

    /**
     * @param array{store_name: string, keys: list<string>, metadata: array<string, string>} $request
     * @param Closure(ConfigurationUpdate): mixed $onUpdate
     */
    public function __construct(
        private readonly array $request,
        private readonly Closure $onUpdate,
        private readonly ConfigurationHandler $configuration,
        private readonly LoggerInterface $logger,
    ) {}

    #[\Override]
    public function serve(Channel $channel, Closure $isRunning): void
    {
        $queue = new MessageQueue($channel, $channel->serverStream(self::SUBSCRIBE, $this->request));
        $this->queue = $queue;
        try {
            Concurrent::race($queue->awaitEnd(...), fn() => $this->receive($queue, $isRunning));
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
     * @param Closure(): bool $isRunning
     */
    private function receive(MessageQueue $queue, Closure $isRunning): void
    {
        $isWanted = static fn(): bool => $isRunning() && $queue->isOpen();
        $isFirst = true;
        while (($bytes = $queue->next($isWanted)) !== null) {
            /** @var array{id: string, items: array<string, array{value: string, version: string, metadata: array<string, string>}>} $message */
            $message = Channel::decode(self::SUBSCRIBE, $bytes);
            if ($isFirst) {
                // The first message confirms the subscription. Reading the values only now leaves no gap for a change.
                $isFirst = false;
                $current = $this->current();
                $deleted = array_keys(array_diff_key($this->known, $current));
                $this->apply($message['id'], $current, array_map(strval(...), $deleted));
            }
            if ($message['items'] !== []) {
                $this->apply($message['id'], ...self::changes($message['items']));
            }
        }
    }

    /**
     * @return array<string, ConfigurationItem>
     */
    private function current(): array
    {
        return $this->configuration->get(
            $this->request['store_name'],
            $this->request['keys'],
            $this->request['metadata'],
        );
    }

    /**
     * @param array<string, array{value: string, version: string, metadata: array<string, string>}> $items
     *
     * @return array{array<string, ConfigurationItem>, list<string>} current values and deleted keys
     */
    private static function changes(array $items): array
    {
        // The store reports a deleted key as an empty item.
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
     * @param array<string, ConfigurationItem> $items
     * @param list<string> $deletedKeys
     */
    private function apply(string $subscriptionId, array $items, array $deletedKeys): void
    {
        $store = $this->request['store_name'];
        // Not merged with the spread operator, which would renumber keys such as "7"
        $this->known = array_diff_key(
            $this->known + array_fill_keys(array_keys($items), true),
            array_flip($deletedKeys),
        );
        try {
            ($this->onUpdate)(new ConfigurationUpdate($store, $subscriptionId, $items, $deletedKeys));
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('Configuration update of store {store} failed: {message}', [
                'store' => $store,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);
        }
    }
}
