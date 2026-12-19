<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Dapr\Client\Transport\SidecarTransport;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Throwable;

/**
 * In-memory {@see SidecarTransport} seam double for actor state commits, reads, and helper requests.
 */
final class SeamSidecarTransport implements SidecarTransport
{
    public function __construct(
        private readonly ActorWorld $world,
        private readonly Seams $seams,
    ) {}

    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        $fiber = ScheduleSession::currentFiberName();
        $this->world->recordSidecarRequest($method, $path, $fiber);

        if ($method === 'POST' && preg_match('#^/v1\.0/actors/([^/]+)/([^/]+)/state$#', $path, $matches) === 1) {
            $type = rawurldecode($matches[1]);
            $id = rawurldecode($matches[2]);
            $key = ActorWorld::keyFor($type, $id);
            $rawBody = is_string($options['body'] ?? null) ? $options['body'] : '[]';
            $decoded = JsonHelper::decode($rawBody);
            /** @var list<array<string, mixed>> $operations */
            $operations = is_array($decoded) ? array_values($decoded) : [];

            try {
                $this->seams->point(Seams::TRANSPORT_COMMIT, [
                    'key' => $key,
                    'type' => $type,
                    'id' => $id,
                    'operations' => $operations,
                ]);
            } catch (Throwable $error) {
                $this->world->applySidecarCommit($key, $operations, false, $fiber);

                throw $error;
            }

            $this->world->applySidecarCommit($key, $operations, true, $fiber);

            return new FulfilledPromise(new Response(204));
        }

        if ($method === 'GET' && preg_match('#^/v1\.0/actors/([^/]+)/([^/]+)/state/([^/]+)$#', $path, $matches) === 1) {
            $type = rawurldecode($matches[1]);
            $id = rawurldecode($matches[2]);
            $property = rawurldecode($matches[3]);
            $key = ActorWorld::keyFor($type, $id);

            $this->seams->point(Seams::TRANSPORT_GET_STATE, [
                'key' => $key,
                'type' => $type,
                'id' => $id,
                'property' => $property,
            ]);

            $state = $this->world->readSidecarState($key, $property);
            if (!$state['found']) {
                return new FulfilledPromise(new Response(204));
            }

            return new FulfilledPromise(
                new Response(200, ['Content-Type' => 'application/json'], JsonHelper::encode($state['value'])),
            );
        }

        $this->seams->point(Seams::TRANSPORT_REQUEST, [
            'method' => $method,
            'path' => $path,
        ]);

        return new FulfilledPromise(new Response(204));
    }
}
