<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Closure;
use Dapr\Helpers\JsonHelper;
use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The answers a test gave the {@see \Dapr\Testing\FakeSidecar}.
 *
 * @internal
 */
final class FakeAnswers
{
    /** @var array<string, mixed> by "METHOD path" */
    private array $always = [];

    /** @var array<string, list<mixed>> each serves one call, by "METHOD path" */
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
     * @return ResponseInterface|Throwable|null `null` when the test set no answer to this call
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
            // @mago-expect analysis:mixed-assignment — an answer is any value the test chose
            $answer = $answer($request);
        }

        return match (true) {
            $answer instanceof Throwable => $answer,
            // A copy with its own body: the same answer can be read by several calls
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
