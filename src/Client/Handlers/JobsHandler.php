<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Handlers\Internal\JobMessage;
use Dapr\Client\Handlers\Internal\RequestFields;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\GrpcTransport;
use Dapr\Client\Internal\Transport\RpcTransport;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Client\Job;
use Dapr\Client\JobFailurePolicy;
use Dapr\Client\SidecarConfig;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Grpc\Internal\AnyValue;
use Dapr\Helpers\Internal\JsonHelper;

// @mago-expect lint:excessive-parameter-list — maps to Dapr jobs API request body fields
final class JobsHandler
{
    private RpcTransport $rpc;

    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     *
     * @param ?RpcTransport $rpc for the operations without an HTTP API; connects to `DAPR_GRPC_ENDPOINT` or
     *                           `DAPR_GRPC_PORT` when omitted
     */
    public function __construct(
        private SidecarTransport $transport,
        ?RpcTransport $rpc = null,
    ) {
        $this->rpc = $rpc ?? new GrpcTransport(SidecarConfig::fromEnvironment());
    }

    /**
     * Schedules a job, which the sidecar delivers to the app when it is due. Give `$schedule`, `$dueTime` or both.
     *
     * @param mixed $data JSON-encodable payload for the job handler
     * @param ?string $schedule cron expression or `@every 1m`-style period
     * @param ?string $dueTime initial trigger time (RFC 3339 timestamp or Go duration such as `10s`)
     * @param ?int $repeats number of triggers; a `$schedule` repeats without limit when omitted
     * @param ?string $ttl when the job expires (same formats as `$dueTime`)
     * @param ?bool $overwrite replaces an existing job of the same name, which is an error otherwise
     * @param JobFailurePolicy|array<string, mixed>|null $failurePolicy policy applied when job execution fails
     */
    public function schedule(
        string $name,
        mixed $data = null,
        ?string $schedule = null,
        ?string $dueTime = null,
        ?int $repeats = null,
        ?string $ttl = null,
        ?bool $overwrite = null,
        JobFailurePolicy|array|null $failurePolicy = null,
    ): void {
        Await::response($this->transport, 'POST', self::path($name), [
            'body' => JsonHelper::encode([
                ...RequestFields::optional('data', $data),
                ...RequestFields::optional('schedule', $schedule),
                ...RequestFields::optional('dueTime', $dueTime),
                ...RequestFields::optional('repeats', $repeats),
                ...RequestFields::optional('ttl', $ttl),
                ...RequestFields::optional('overwrite', $overwrite),
                ...RequestFields::optional('failure_policy', $failurePolicy),
            ]),
        ]);
    }

    /**
     * Retrieves the job named `$name`. Dapr 1.19 reports missing jobs as HTTP 500 with error code
     * `DAPR_SCHEDULER_GET_JOB`, so missing jobs throw like any other error; `null` is returned only for a 2xx response
     * without a job body.
     *
     * @throws DaprException when the sidecar returns an error status (including missing jobs)
     */
    public function get(string $name): ?Job
    {
        $response = Await::response($this->transport, 'GET', self::path($name));
        if ($response->getStatusCode() !== 200) {
            return null;
        }
        $body = $response->getBody()->getContents();
        // @mago-expect analysis:mixed-assignment — JSON decoding is mixed by contract; the result is narrowed below.
        $job = ResponseJson::parse($response, $body, 'a JSON object or null');

        return match (true) {
            $job === null => null,
            is_array($job) => Job::fromArray([...$job, 'data' => AnyValue::unwrap($job['data'] ?? null)]),
            default => throw MalformedResponse::expected('a JSON object or null', $response, $body),
        };
    }

    /**
     * Deletes the job named `$name`.
     *
     * @throws DaprException when the sidecar rejects the call or cannot be reached
     */
    public function delete(string $name): void
    {
        Await::response($this->transport, 'DELETE', self::path($name));
    }

    /**
     * Lists every job of this app.
     *
     * @return list<Job>
     *
     * @throws DaprException when the sidecar rejects the call or cannot be reached
     */
    public function list(): array
    {
        /** @var array{jobs: list<array<string, mixed>>} $response */
        $response = $this->rpc->call('dapr.proto.runtime.v1.Dapr/ListJobs', []);

        return array_map(JobMessage::toJob(...), $response['jobs']);
    }

    /**
     * Deletes every job of this app whose name starts with `$prefix`.
     *
     * @throws \InvalidArgumentException when `$prefix` is empty, which would delete all jobs
     * @throws DaprException when the sidecar rejects the call or cannot be reached
     */
    public function deleteByPrefix(string $prefix): void
    {
        if ($prefix === '') {
            throw new \InvalidArgumentException('An empty prefix would delete every job of the app');
        }
        $this->rpc->call('dapr.proto.runtime.v1.Dapr/DeleteJobsByPrefix', ['name_prefix' => $prefix]);
    }

    private static function path(string $name): string
    {
        return '/v1.0/jobs/' . PathSegment::encode($name, 'name');
    }
}
