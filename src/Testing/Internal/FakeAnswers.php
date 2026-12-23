<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Closure;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Registry of stub responses configured on {@see \Dapr\Testing\FakeSidecar}.
 *
 * @internal
 */
final class FakeAnswers
{
    /** @var array<string, mixed> keyed by "METHOD path" */
    private array $always = [];

    /** @var array<string, list<mixed>> FIFO one-shot responses keyed by "METHOD path" */
    private array $once = [];

    public function always(string $method, string $path, mixed $answer): void
    {
        $this->always[self::key($method, $path)] = $answer;
    }

    public function once(string $method, string $path, mixed $answer): void
    {
        $this->once[self::key($method, $path)][] = $answer;
    }

    /**
     * @return ResponseInterface|Throwable|null `null` when no stub response matches this request
     */
    public function for(RecordedRequest $request): ResponseInterface|Throwable|null
    {
        $key = "{$request->method} {$request->path}";
        $queued = $this->once[$key] ?? [];
        if ($queued !== []) {
            $this->once[$key] = array_slice($queued, 1);

            return self::resolve($queued[0], $request);
        }

        return array_key_exists($key, $this->always) ? self::resolve($this->always[$key], $request) : null;
    }

    private static function resolve(mixed $answer, RecordedRequest $request): ResponseInterface|Throwable
    {
        if ($answer instanceof Closure) {
            // @mago-expect analysis:mixed-assignment — stub responses are arbitrary test-supplied values
            $answer = $answer($request);
        }

        return match (true) {
            $answer instanceof Throwable => $answer,
            // Clone with a fresh body stream so the same response can be reused across calls.
            $answer instanceof ResponseInterface => new Response(
                $answer->getStatusCode(),
                $answer->getHeaders(),
                (string) $answer->getBody(),
            ),
            $answer === null => new Response(204),
            default => new Response(200, ['Content-Type' => 'application/json'], JsonHelper::encode($answer)),
        };
    }

    private static function key(string $method, string $path): string
    {
        return str_starts_with($path, '/') && !str_contains($path, '?')
            ? strtoupper($method) . ' ' . $path
            : throw new InvalidArgumentException(
                "'{$path}' must be an API path without a query, such as /v1.0/secrets/vault/db",
            );
    }
}
