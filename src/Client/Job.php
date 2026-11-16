<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Hydrator;

/**
 * A scheduled job as the sidecar reports it.
 */
final readonly class Job
{
    /**
     * @param array<array-key, mixed>|null $failurePolicy the `failure_policy` the job was scheduled with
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
     * @param array<array-key, mixed> $job the sidecar's JSON for one job
     */
    public static function fromArray(array $job): self
    {
        $string = static fn(string $key): ?string => is_string($job[$key] ?? null) ? $job[$key] : null;

        return new self(
            name: $string('name') ?? '',
            data: $job['data'] ?? null,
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
     * The job's data hydrated into `$as`, such as a class with `fromArray()`.
     */
    public function getData(string $as = 'mixed'): mixed
    {
        return Hydrator::hydrate($as, $this->data);
    }
}
