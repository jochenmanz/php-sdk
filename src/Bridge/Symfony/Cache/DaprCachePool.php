<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Bridge\Symfony\Cache\Internal\CacheEnvelope;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Symfony\Component\Cache\Adapter\AbstractAdapter;

/**
 * A Symfony cache pool in a Dapr state store. As with the other pools of Symfony, a failed call is a miss, or `false` for a
 * write, and a warning in the log.
 */
final class DaprCachePool extends AbstractAdapter
{
    private readonly CacheEnvelope $envelope;

    /**
     * @param ?string $serializationKey signs the entries, which allows objects in them
     * @param int $defaultLifetime seconds until an entry without an expiry of its own expires, `0` for never
     */
    public function __construct(
        private readonly StateHandler $state,
        private readonly string $storeName = 'statestore',
        private readonly string $prefix = 'cache:',
        #[\SensitiveParameter]
        ?string $serializationKey = null,
        int $defaultLifetime = 0,
    ) {
        parent::__construct('', $defaultLifetime);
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
            $entry = $this->envelope->decode($id, $this->state->get($this->storeName, $this->prefix . $id)->value);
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
     * Dapr cannot list the keys of a store.
     */
    #[\Override]
    protected function doClear(string $namespace): bool
    {
        return false;
    }

    #[\Override]
    protected function doDelete(array $ids): bool
    {
        $this->state->delete(
            $this->storeName,
            ...array_map(fn(string $id): string => $this->prefix . $id, array_values($ids)),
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
        $items = [];
        $refused = [];
        $expiration = $lifetime > 0 ? time() + $lifetime : null;
        // @mago-expect analysis:mixed-assignment — A cache takes any value.
        foreach ($values as $id => $value) {
            $entry = $this->envelope->encode((string) $id, $value, $expiration);
            if ($entry === null) {
                $refused[] = $id;
                continue;
            }
            $metadata = $lifetime > 0 ? ['ttlInSeconds' => $lifetime] : [];
            $items[] = new StateItem($this->prefix . $id, $entry, metadata: $metadata);
        }
        if ($items !== []) {
            $this->state->save($this->storeName, ...$items);
        }

        return $refused;
    }
}
