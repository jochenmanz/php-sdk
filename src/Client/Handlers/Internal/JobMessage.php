<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Client\Job;
use Dapr\Client\JobFailurePolicy;
use Dapr\Grpc\Internal\AnyValue;

/**
 * Reads the `Job` message of the sidecar into the {@see Job} that the HTTP API returns.
 *
 * @internal
 */
final class JobMessage
{
    private function __construct() {}

    /**
     * @param array<string, mixed> $message
     */
    public static function toJob(array $message): Job
    {
        /** @var array{
         *     name: string,
         *     schedule?: string,
         *     repeats?: int,
         *     due_time?: string,
         *     ttl?: string,
         *     data?: array{type_url: string, value: string},
         *     failure_policy?: array{drop?: array{}, constant?: array{interval?: array{seconds: int, nanos: int}, max_retries?: int}},
         * } $message
         */
        return new Job(
            $message['name'],
            AnyValue::decode($message['data'] ?? null),
            $message['schedule'] ?? null,
            $message['due_time'] ?? null,
            $message['repeats'] ?? null,
            $message['ttl'] ?? null,
            array_key_exists('failure_policy', $message)
                ? JobFailurePolicy::fromArray(self::failurePolicy($message['failure_policy']))
                : null,
        );
    }

    /**
     * @param array{drop?: array{}, constant?: array{interval?: array{seconds: int, nanos: int}, max_retries?: int}} $policy
     *
     * @return array<string, array<string, int|string>>
     */
    private static function failurePolicy(array $policy): array
    {
        if (!array_key_exists('constant', $policy)) {
            return ['drop' => []];
        }
        $interval = $policy['constant']['interval'] ?? null;
        $retries = $policy['constant']['max_retries'] ?? null;

        return ['constant' => [
            ...($interval === null ? [] : ['interval' => self::duration($interval['seconds'], $interval['nanos'])]),
            ...($retries === null ? [] : ['maxRetries' => $retries]),
        ]];
    }

    private static function duration(int $seconds, int $nanos): string
    {
        return $nanos === 0 ? "{$seconds}s" : rtrim(sprintf('%d.%09d', $seconds, $nanos), '0') . 's';
    }
}
