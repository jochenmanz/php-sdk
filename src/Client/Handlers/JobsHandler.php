<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Handlers\Internal\RequestFields;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Job;
use Dapr\Client\JobFailurePolicy;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:excessive-parameter-list — maps to Dapr jobs API request body fields
class JobsHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * @param ?string $schedule cron expression or `@every 1m`-style period
     * @param ?string $dueTime initial trigger time (RFC 3339 timestamp or Go duration such as `10s`)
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
        Await::on(
            $this->scheduleRequest($name, $data, $schedule, $dueTime, $repeats, $ttl, $overwrite, $failurePolicy),
            $this->transport,
        );
    }

    /**
     * @return PromiseInterface<null>
     */
    private function scheduleRequest(
        string $name,
        mixed $data,
        ?string $schedule,
        ?string $dueTime,
        ?int $repeats,
        ?string $ttl,
        ?bool $overwrite,
        JobFailurePolicy|array|null $failurePolicy,
    ): PromiseInterface {
        $body = [
            ...RequestFields::optional('data', $data),
            ...RequestFields::optional('schedule', $schedule),
            ...RequestFields::optional('dueTime', $dueTime),
            ...RequestFields::optional('repeats', $repeats),
            ...RequestFields::optional('ttl', $ttl),
            ...RequestFields::optional('overwrite', $overwrite),
            ...RequestFields::optional('failure_policy', $failurePolicy),
        ];

        return PromiseHandler::handle(
            $this->transport->request('POST', '/v1.0/jobs/' . PathSegment::encode($name, 'name'), [
                'body' => JsonHelper::encode($body),
            ]),
            static fn(ResponseInterface $response): null => null,
        );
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
        return Await::on($this->getRequest($name), $this->transport);
    }

    /**
     * @return PromiseInterface<Job|null>
     */
    private function getRequest(string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', '/v1.0/jobs/' . PathSegment::encode($name, 'name')),
            static fn(ResponseInterface $response): ?Job => $response->getStatusCode() === 200
                ? self::decodeJob($response)
                : null,
        );
    }

    private static function decodeJob(ResponseInterface $response): ?Job
    {
        $body = $response->getBody()->getContents();
        // @mago-expect analysis:mixed-assignment — JSON decoding is mixed by contract; the result is narrowed below.
        $job = ResponseJson::parse($response, $body, 'a JSON object or null');

        return match (true) {
            $job === null => null,
            is_array($job) => Job::fromArray($job),
            default => throw MalformedResponse::expected('a JSON object or null', $response, $body),
        };
    }

    public function delete(string $name): void
    {
        Await::on($this->deleteRequest($name), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function deleteRequest(string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('DELETE', '/v1.0/jobs/' . PathSegment::encode($name, 'name')),
            static fn(ResponseInterface $response): null => null,
        );
    }
}
