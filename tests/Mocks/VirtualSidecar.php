<?php

declare(strict_types=1);

namespace Dapr\Mocks;

use Dapr\Client\Transport\PollableTransport;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;

/**
 * A sidecar with a virtual clock: every scheduler pump advances it by one tick, and a call to state key `k` answers
 * after `latency[k]` ticks (default 1). Keys listed in `failing` answer with a 500. It is both the transport and the
 * scheduler's ticker, so a test controls completion order without sleeping.
 */
final class VirtualSidecar implements PollableTransport, Ticker
{
    public int $now = 0;
    public int $cancelled = 0;
    /** @var list<array<string, mixed>> the request headers, in the order they were sent */
    public array $headers = [];
    /** @var list<string> the request bodies, in the order they were sent */
    public array $bodies = [];
    /** @var list<string> keys in the order they were requested */
    public array $requested = [];
    /** @var array<int, array{due: int, key: string, promise: Promise, body: string}> */
    private array $pending = [];
    private int $nextId = 0;

    /**
     * @param array<string, int> $latency ticks until the answer, by state key
     * @param list<string> $failing keys the sidecar rejects
     * @param int $defaultLatency ticks for a key `latency` does not list
     * @param bool $polled false for a transport the scheduler does not poll, like a caller-supplied Guzzle client: its
     *                     promises settle only when waited on
     */
    public function __construct(
        private readonly array $latency = [],
        private readonly array $failing = [],
        private readonly bool $polled = true,
        private readonly int $defaultLatency = 1,
    ) {}

    #[\Override]
    public function isPolled(): bool
    {
        return $this->polled;
    }

    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        $key = rawurldecode(basename($path));
        $this->requested[] = $key;
        $this->bodies[] = (string) ($options['body'] ?? '');
        $this->headers[] = $options['headers'] ?? [];
        $id = $this->nextId++;
        $promise = new Promise(
            function () use ($id): void {
                // what Guzzle's wait function does: drive the transfer until it settles
                while (isset($this->pending[$id])) {
                    $this->tick();
                }
            },
            function () use ($id): void {
                unset($this->pending[$id]);
                ++$this->cancelled;
            },
        );
        $this->pending[$id] = [
            'due' => $this->now + ($this->latency[$key] ?? $this->defaultLatency),
            'key' => $key,
            'promise' => $promise,
            'body' => (string) ($options['body'] ?? ''),
        ];

        return $promise;
    }

    #[\Override]
    public function tick(): void
    {
        ++$this->now;
        foreach ($this->pending as $id => $call) {
            if ($call['due'] > $this->now) {
                continue;
            }
            unset($this->pending[$id]);
            if (in_array($call['key'], $this->failing, true)) {
                $call['promise']->reject(DaprException::fromResponse(
                    new Response(500, [], '{"errorCode":"ERR_BOOM","message":"' . $call['key'] . '"}'),
                ));
                continue;
            }
            $call['promise']->resolve(new Response(200, ['Etag' => 'e-' . $call['key']], $this->answer($call)));
        }
    }

    #[\Override]
    public function inFlight(): int
    {
        return count($this->pending);
    }

    /**
     * @param array{key: string, body: string} $call
     */
    private function answer(array $call): string
    {
        if ($call['key'] !== 'bulk') {
            return json_encode(['key' => $call['key']]);
        }
        // a bulk read finds every requested key, with the value 1
        $keys = json_decode($call['body'], true)['keys'] ?? [];

        return json_encode(array_map(static fn(string $key): array => [
            'key' => $key,
            'data' => 1,
            'etag' => 'e-' . $key,
        ], $keys));
    }
}
