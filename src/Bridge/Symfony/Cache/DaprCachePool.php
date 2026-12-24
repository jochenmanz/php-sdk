<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Bridge\Symfony\Cache\Internal\CacheEnvelope;
use Dapr\Bridge\Symfony\Cache\Internal\PoolVersion;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Symfony\Component\Cache\Adapter\AbstractAdapter;

/**
 * A Symfony cache pool in a Dapr state store. As with the other pools of Symfony, a failed call is a miss, or `false` for a
 * write, and a warning in the log.
 */
final class DaprCachePool extends AbstractAdapter
{
    /** No entry has this key, because Symfony puts a colon only after a namespace. */
    private const string VERSION = ':version';

    private readonly CacheEnvelope $envelope;

    private readonly PoolVersion $version;

    /**
     * @param ?string $serializationKey signs the entries, which allows objects in them
     */
    public function __construct(
        private readonly StateHandler $state,
        private readonly string $storeName = 'statestore',
        private readonly string $prefix = 'cache:',
        #[\SensitiveParameter]
        ?string $serializationKey = null,
    ) {
        parent::__construct();
        $this->version = new PoolVersion();
        $this->envelope = new CacheEnvelope($storeName, $prefix, $serializationKey);
    }

    /**
     * Reads one key after the other, so that the first failed call ends it: the adapter counts the rest as misses.
     *
     * @return \Generator<string, mixed>
     */
    #[\Override]
    protected function doFetch(array $ids): \Generator
    {
        /** @var string $id */
        foreach (array_unique($ids) as $id) {
            $key = $this->version() . $id;
            $entry = $this->envelope->decode($key, $this->state->get($this->storeName, $this->prefix . $key)->value);
            if ($entry !== null) {
                yield $id => $entry['value'];
            }
        }
    }

    #[\Override]
    protected function doHave(string $id): bool
    {
        return $this->doFetch([$id])->valid();
    }

    /**
     * Dapr cannot list the keys of a store, so this gives all of them another name.
     */
    #[\Override]
    protected function doClear(string $namespace): bool
    {
        $version = bin2hex(random_bytes(6)) . ':';
        $this->state->save($this->storeName, new StateItem($this->prefix . self::VERSION, $version));
        $this->version->value = $version;

        return true;
    }

    /**
     * Empty until the pool is cleared for the first time. Symfony's own versions (`enableVersioning()`) are not used, because they
     * put a wrong one in place while the right one is read, or when it cannot be read: a delete would then miss its entry.
     */
    private function version(): string
    {
        if ($this->version->value === null) {
            // @mago-expect analysis:mixed-assignment — stored values have any type
            $stored = $this->state->get($this->storeName, $this->prefix . self::VERSION)->value;
            // Another task may have read it, or cleared the pool, in the meantime.
            // @mago-expect analysis:redundant-null-coalesce — the analyzer does not see the other task
            $this->version->value ??= is_string($stored) ? $stored : '';
        }

        return $this->version->value;
    }

    /**
     * Symfony calls this between two requests or messages, so that the next one notices when another process has cleared the pool.
     */
    #[\Override]
    public function reset(): void
    {
        parent::reset();
        $this->version->value = null;
    }

    #[\Override]
    protected function doDelete(array $ids): bool
    {
        $prefix = $this->prefix . $this->version();
        $this->state->delete(
            $this->storeName,
            ...array_map(static fn(string $id): string => $prefix . $id, array_values($ids)),
        );

        return true;
    }

    /**
     * @param array<array-key, mixed> $values by ID, which PHP turns into an integer if it is numeric
     *
     * @return list<array-key> the IDs whose values cannot be stored
     */
    #[\Override]
    protected function doSave(array $values, int $lifetime): array
    {
        $version = $this->version();
        $items = [];
        $refused = [];
        $expiration = $lifetime > 0 ? time() + $lifetime : null;
        // @mago-expect analysis:mixed-assignment — A cache takes any value.
        foreach ($values as $id => $value) {
            $entry = $this->envelope->encode($version . $id, $value, $expiration);
            if ($entry === null) {
                $refused[] = $id;
                continue;
            }
            $metadata = $lifetime > 0 ? ['ttlInSeconds' => $lifetime] : [];
            $items[] = new StateItem($this->prefix . $version . $id, $entry, metadata: $metadata);
        }
        if ($items !== []) {
            $this->state->save($this->storeName, ...$items);
        }

        return $refused;
    }
}
