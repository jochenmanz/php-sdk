<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Hydrator;

final readonly class Job
{
    /**
     * @param array<array-key, mixed>|null $failurePolicy
     */
    // @mago-expect lint:excessive-parameter-list — the fields of the Dapr job
    public function __construct(
        public string $name,
        public mixed $data = null,
        public ?string $schedule = null,
        public ?string $dueTime = null,
        public ?int $repeats = null,
        public ?string $ttl = null,
        public ?array $failurePolicy = null,
    ) {}

    /**
     * @param array<array-key, mixed> $job
     */
    public static function fromArray(array $job): self
    {
        $string = static fn(string $key): ?string => is_string($job[$key] ?? null) ? $job[$key] : null;

        return new self(
            name: $string('name') ?? '',
            data: self::unwrap($job['data'] ?? null),
            schedule: $string('schedule'),
            dueTime: $string('dueTime'),
            repeats: is_int($job['repeats'] ?? null) ? $job['repeats'] : null,
            ttl: $string('ttl'),
            failurePolicy: match (true) {
                is_array($job['failurePolicy'] ?? null) => $job['failurePolicy'],
                is_array($job['failure_policy'] ?? null) => $job['failure_policy'],
                default => null,
            },
        );
    }

    /**
     * The sidecar stores the data as a protobuf `Any` and returns it over HTTP with that envelope.
     */
    private static function unwrap(mixed $data): mixed
    {
        $isEnvelope =
            is_array($data)
            && count($data) === 2
            && array_key_exists('value', $data)
            && is_string($data['@type'] ?? null)
            && str_starts_with($data['@type'], 'type.googleapis.com/google.protobuf.');

        return $isEnvelope ? $data['value'] : $data;
    }

    public function getData(string $as = 'mixed'): mixed
    {
        return Hydrator::hydrate($as, $this->data);
    }
}
