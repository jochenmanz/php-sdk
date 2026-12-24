<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * The state of the actors in a {@see \Dapr\Testing\FakeSidecar}.
 *
 * @internal
 */
final class FakeActorStates
{
    /** @var array<string, array<array-key, string>> JSON by actor and key */
    private array $states = [];

    /**
     * @param list<string> $segments decoded path segments following `/v1.0/actors/`
     *
     * @return ResponseInterface|null `null` for unsimulated operations
     */
    public function answer(RecordedRequest $request, array $segments): ?ResponseInterface
    {
        [$type, $id, $api, $key] = [...$segments, '', '', '', ''];
        $isState = $api === 'state';

        return match (true) {
            $isState && $request->method === 'GET' => $this->read("{$type}||{$id}", $key),
            $isState && $request->method === 'POST' => $this->save(
                "{$type}||{$id}",
                StateWrite::fromActor($request->body),
            ),
            default => null,
        };
    }

    private function read(string $actor, string $key): ResponseInterface
    {
        $json = $this->states[$actor][$key] ?? null;

        return $json === null ? new Response(204) : new Response(200, ['Content-Type' => 'application/json'], $json);
    }

    /** @param list<StateWrite> $writes */
    private function save(string $actor, array $writes): ResponseInterface
    {
        foreach ($writes as $write) {
            if ($write->delete) {
                unset($this->states[$actor][$write->key]);
                continue;
            }
            $this->states[$actor][$write->key] = $write->json;
        }

        return new Response(204);
    }
}
