<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Dapr\Client\Internal\Transport\PollableTransport;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;

final class VirtualSidecar implements PollableTransport, Ticker
{
    public int $now = 0;
    public int $cancelled = 0;
    public int $blockingWaits = 0;
    /** @var list<array<string, mixed>> */
    public array $headers = [];
    /** @var list<string> */
    public array $bodies = [];
    /** @var list<string> */
    public array $paths = [];
    /** @var list<string> */
    public array $requested = [];
    /** @var array<int, array{due: int, key: string, promise: Promise, body: string, path: string}> */
    private array $pending = [];
    private int $nextId = 0;

    /**
     * @param array<string, int> $latency ticks before responding, keyed by state key or full request path
     * @param list<string> $failing
     * @param int $defaultLatency ticks for keys not listed in `$latency`
     * @param (\Closure(string, string): ?array{0: int, 1: string, 2?: array<string, string>})|null $answers returns `[status, body, headers]` for a path and request body, or `null` for the default response
     * @param bool $polled false for an unpolled transport (such as a caller-supplied Guzzle client), whose promises settle only when waited on
     */
    public function __construct(
        private readonly array $latency = [],
        private readonly array $failing = [],
        private readonly bool $polled = true,
        private readonly int $defaultLatency = 1,
        private readonly ?\Closure $answers = null,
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
        $this->paths[] = $path;
        $this->bodies[] = (string) ($options['body'] ?? '');
        $this->headers[] = $options['headers'] ?? [];
        $id = $this->nextId++;
        $promise = new Promise(
            function () use ($id): void {
                ++$this->blockingWaits;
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
            'due' => $this->now + ($this->latency[$path] ?? $this->latency[$key] ?? $this->defaultLatency),
            'key' => $key,
            'promise' => $promise,
            'body' => (string) ($options['body'] ?? ''),
            'path' => $path,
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
            $response = $this->respond($call);
            $response->getStatusCode() < 400
                ? $call['promise']->resolve($response)
                : $call['promise']->reject(DaprException::fromResponse($response));
        }
    }

    #[\Override]
    public function inFlight(): int
    {
        return count($this->pending);
    }

    /**
     * @param array{key: string, body: string, path: string} $call
     */
    private function respond(array $call): Response
    {
        $custom = $this->answers === null ? null : ($this->answers)($call['path'], $call['body']);
        if ($custom !== null) {
            return new Response($custom[0], $custom[2] ?? [], $custom[1]);
        }
        if (in_array($call['key'], ['healthz', 'outbound'], true)) {
            return new Response(204);
        }
        if (preg_match('#/v1\.0/actors/[^/]+/[^/]+/(reminders|timers)/[^/]+$#', $call['path']) === 1) {
            return new Response(204);
        }
        $routes = [
            '#/workflows/dapr/[^/]+/start$#' => '{"instanceID":"wf"}',
            '#/workflows/dapr/[^/]+$#' => '{"instanceID":"wf","runtimeStatus":"RUNNING","createdAt":"2025-01-01T00:00:00Z","lastUpdatedAt":"2025-01-01T00:00:00Z"}',
            '#/v1\.0-alpha1/lock/#' => '{"success":true}',
            '#/v1\.0-alpha1/unlock/#' => '{"status":0}',
            '#/configuration/[^/]+/subscribe$#' => '{"id":"sub-1"}',
            '#/unsubscribe$#' => '{"ok":true}',
            '#/v1\.0/configuration/[^/]+$#' => '{}',
        ];
        foreach ($routes as $pattern => $body) {
            if (preg_match($pattern, $call['path']) === 1) {
                return new Response(200, [], $body);
            }
        }

        return new Response(200, ['Etag' => 'e-' . $call['key']], $this->answer($call));
    }

    /**
     * @param array{key: string, body: string} $call
     */
    private function answer(array $call): string
    {
        if ($call['key'] !== 'bulk') {
            return json_encode(['key' => $call['key']]);
        }
        $keys = json_decode($call['body'], true)['keys'] ?? [];

        return json_encode(array_map(static fn(string $key): array => [
            'key' => $key,
            'data' => 1,
            'etag' => 'e-' . $key,
        ], $keys));
    }
}
