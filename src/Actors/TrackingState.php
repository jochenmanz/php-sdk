<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Cache\CacheInterface;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\State\Transaction;

/**
 * EXPERIMENT, see "The alternative" in EXPERIMENT.md: today's lazy state, which also notices a change inside an array or an
 * object. It hands out each value by reference and compares its JSON when it is saved. This would go into `ActorState`.
 */
abstract class TrackingState extends ActorState
{
    /** @var array<string, mixed> the values that were handed out */
    private array $read = [];
    /** @var array<string, string> their JSON when they were read or last sent */
    private array $json = [];
    private CacheInterface $values;

    #[\Override]
    public function init(ActorReference $reference, CacheInterface $cache): void
    {
        parent::init($reference, $cache);
        $this->values = $cache;
    }

    #[\Override]
    public function &__get(string $key): mixed
    {
        if (!array_key_exists($key, $this->read)) {
            $value = parent::__get($key);
            $this->json[$key] = JsonHelper::encode($value);
            $this->read[$key] = $value;
        }

        return $this->read[$key];
    }

    #[\Override]
    public function __set(string $key, mixed $value): void
    {
        parent::__set($key, $value);
        unset($this->read[$key], $this->json[$key]);
    }

    #[\Override]
    public function __unset(string $key): void
    {
        parent::__unset($key);
        unset($this->read[$key], $this->json[$key]);
    }

    #[\Override]
    protected function stage(Transaction $pending): Transaction
    {
        foreach (array_keys($this->read) as $key) {
            $json = JsonHelper::encode($this->read[$key]);
            if ($json === $this->json[$key]) {
                continue;
            }
            $value = JsonHelper::decode($json);
            $this->values->setKey($key, $value);
            $pending->upsert($key, json_decode($json, false, 512, JSON_THROW_ON_ERROR));
            $this->json[$key] = $json;
        }

        return $pending;
    }

    /** @return list<string> keys that were changed after they had been sent; the next read gives what was sent */
    public function dropLateWrites(): array
    {
        $late = [];
        foreach (array_keys($this->read) as $key) {
            if (JsonHelper::encode($this->read[$key]) !== $this->json[$key]) {
                $late[] = $key;
                unset($this->read[$key], $this->json[$key]);
            }
        }

        return $late;
    }

    #[\Override]
    public function rollBack(): void
    {
        parent::rollBack();
        $this->read = $this->json = [];
    }
}
