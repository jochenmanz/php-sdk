<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * One state store of the {@see \Dapr\Testing\FakeSidecar}. Its answers are those of Dapr 1.19 with `state.in-memory`.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per state operation of the sidecar's API
// @mago-expect lint:kan-defect — the same branches
final class FakeStateStore
{
    /** @var array<array-key, array{json: string, etag: string}> */
    private array $items = [];

    private int $version = 0;

    /**
     * @param string|null $key the decoded path segment after the store's name
     *
     * @return ResponseInterface|null `null` for a call that is not simulated
     */
    public function answer(RecordedRequest $request, ?string $key): ?ResponseInterface
    {
        if ($request->method === 'POST') {
            return match ($key) {
                null => $this->save(StateWrite::fromSave($request->body)),
                'transaction' => $this->transact(StateWrite::fromTransaction($request->body)),
                'bulk' => $this->readMany($request),
                default => null,
            };
        }

        return match (true) {
            $key === null => null,
            $request->method === 'GET' => $this->read($key),
            $request->method === 'DELETE' => $this->delete(StateWrite::delete(
                $key,
                $request->headers['if-match'] ?? '',
            )),
            default => null,
        };
    }

    private function read(string $key): ResponseInterface
    {
        $item = $this->items[$key] ?? null;

        return (
            $item === null
                ? new Response(204)
                : new Response(200, ['Content-Type' => 'application/json', 'Etag' => $item['etag']], $item['json'])
        );
    }

    private function readMany(RecordedRequest $request): ResponseInterface
    {
        /** @var array{keys: list<string>} $body */
        $body = $request->json();
        $found = [];
        foreach ($body['keys'] as $key) {
            $item = $this->items[$key] ?? null;
            $name = json_encode($key, JSON_THROW_ON_ERROR);
            $found[] = $item === null
                ? "{\"key\":{$name}}"
                : "{\"key\":{$name},\"data\":{$item['json']},\"etag\":\"{$item['etag']}\"}";
        }

        return self::json(200, '[' . implode(',', $found) . ']');
    }

    /**
     * Saves every item whose ETag matches, as the sidecar does, even when another one fails.
     *
     * @param list<StateWrite> $writes
     */
    private function save(array $writes): ResponseInterface
    {
        $conflict = null;
        foreach ($writes as $write) {
            $mismatch = $this->mismatch($write);
            if ($mismatch === null) {
                $this->apply($write);
            }
            $conflict ??= $mismatch;
        }

        return $conflict === null ? new Response(204) : self::error(409, 'ERR_STATE_SAVE', $conflict);
    }

    private function delete(StateWrite $write): ResponseInterface
    {
        $conflict = $this->mismatch($write);
        if ($conflict !== null) {
            return self::error(409, 'ERR_STATE_DELETE', $conflict);
        }
        $this->apply($write);

        return new Response(204);
    }

    /**
     * @param list<StateWrite> $writes
     */
    private function transact(array $writes): ResponseInterface
    {
        // Every ETag is compared with the state before the transaction, as the sidecar does
        foreach ($writes as $write) {
            $conflict = $this->mismatch($write);
            if ($conflict !== null) {
                // A stale ETag inside a transaction is a 500, not a 409
                return self::error(500, 'ERR_STATE_TRANSACTION', $conflict);
            }
        }
        foreach ($writes as $write) {
            $this->apply($write);
        }

        return new Response(204);
    }

    private function apply(StateWrite $write): void
    {
        if ($write->delete) {
            unset($this->items[$write->key]);

            return;
        }
        $this->version++;
        $this->items[$write->key] = ['json' => $write->json, 'etag' => (string) $this->version];
    }

    private function mismatch(StateWrite $write): ?string
    {
        $current = $this->items[$write->key]['etag'] ?? null;
        if ($write->etag !== '') {
            return $write->etag === $current
                ? null
                : "possible etag mismatch: key {$write->key} has "
                . ($current === null ? 'no value' : "etag {$current}")
                . ", expected etag {$write->etag}";
        }

        return $write->firstWrite && $current !== null
            ? "possible etag mismatch: key {$write->key} already exists and no etag was passed"
            : null;
    }

    private static function error(int $status, string $code, string $message): ResponseInterface
    {
        return self::json($status, json_encode(['errorCode' => $code, 'message' => $message], JSON_THROW_ON_ERROR));
    }

    private static function json(int $status, string $body): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json'], $body);
    }
}
