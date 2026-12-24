<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Internal\Hydrator;

final readonly class Job
{
    /**
     * @internal
     *
     * @param mixed $data the data decoded from JSON
     * @param string|null $schedule cron expression or `@every 1m`-style period
     * @param string|null $dueTime initial trigger time (RFC 3339 timestamp or Go duration such as `10s`)
     */
    // @mago-expect lint:excessive-parameter-list — the fields of the Dapr job
    public function __construct(
        public string $name,
        public mixed $data = null,
        public ?string $schedule = null,
        public ?string $dueTime = null,
        public ?int $repeats = null,
        public ?string $ttl = null,
        public ?JobFailurePolicy $failurePolicy = null,
    ) {}

    /**
     * @param array<array-key, mixed> $job
     *
     * @internal reads the sidecar's answer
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
                is_array($job['failurePolicy'] ?? null) => JobFailurePolicy::fromArray($job['failurePolicy']),
                is_array($job['failure_policy'] ?? null) => JobFailurePolicy::fromArray($job['failure_policy']),
                default => null,
            },
        );
    }

    /**
     * Hydrates the data into a class or a raw type such as `int`, like the `$as` parameter of client read methods.
     *
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $type
     *
     * @return ($type is 'mixed' ? mixed : ($type is 'array' ? array<array-key, mixed>|null : ($type is 'string' ? string|null : ($type is 'int' ? int|null : ($type is 'float' ? float|null : ($type is 'bool' ? bool|null : T|null))))))
     *
     * @throws \InvalidArgumentException when the data does not fit the type
     */
    public function dataAs(string $type): mixed
    {
        return Hydrator::hydrate($type, $this->data);
    }
}
