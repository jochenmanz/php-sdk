<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Job;
use Dapr\Client\JobFailurePolicy;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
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
     * Schedules a job; the sidecar calls the app's job handler ({@see \Dapr\AppCallback\DaprAppBuilder::job()}) when it
     * is due.
     *
     * @param ?string $schedule a cron expression or `@every 1m`-style period
     * @param ?string $dueTime when to trigger first: an RFC 3339 time or a Go duration such as `10s`
     * @param JobFailurePolicy|array<string, mixed>|null $failurePolicy what to do when the app fails to handle it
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
        mixed $data = null,
        ?string $schedule = null,
        ?string $dueTime = null,
        ?int $repeats = null,
        ?string $ttl = null,
        ?bool $overwrite = null,
        JobFailurePolicy|array|null $failurePolicy = null,
    ): PromiseInterface {
        $body = [];
        if ($data !== null) {
            $body['data'] = $data;
        }
        if ($schedule !== null) {
            $body['schedule'] = $schedule;
        }
        if ($dueTime !== null) {
            $body['dueTime'] = $dueTime;
        }
        if ($repeats !== null) {
            $body['repeats'] = $repeats;
        }
        if ($ttl !== null) {
            $body['ttl'] = $ttl;
        }
        if ($overwrite !== null) {
            $body['overwrite'] = $overwrite;
        }
        if ($failurePolicy !== null) {
            $body['failure_policy'] = $failurePolicy;
        }

        return PromiseHandler::handle($this->transport->request('POST', '/v1.0/jobs/' . rawurlencode($name), [
            'body' => JsonHelper::encode($body),
        ]), static fn(ResponseInterface $response): null => null);
    }

    /**
     * The job named `$name`; null when the sidecar answers `404 Not Found` for it.
     *
     * @throws DaprException for any other error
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
            $this->transport->request('GET', '/v1.0/jobs/' . rawurlencode($name)),
            static fn(ResponseInterface $response): ?Job => $response->getStatusCode() === 200
                ? self::decodeJob($response->getBody()->getContents())
                : null,
            // The transport turns every error status into an exception: only "no such job" means null
            static fn(\Throwable $failure): ?Job => $failure instanceof DaprException
                && $failure->getStatusCode() === 404
                    ? null
                    : throw $failure,
        );
    }

    private static function decodeJob(string $json): ?Job
    {
        // @mago-expect analysis:mixed-assignment — JSON decoding is mixed by contract; the result is narrowed below.
        $job = JsonHelper::decode($json);

        return match (true) {
            $job === null => null,
            is_array($job) => Job::fromArray($job),
            default => throw new \TypeError('A decoded job must be an array or null.'),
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
            $this->transport->request('DELETE', '/v1.0/jobs/' . rawurlencode($name)),
            static fn(ResponseInterface $response): null => null,
        );
    }
}
