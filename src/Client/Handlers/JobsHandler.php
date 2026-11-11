<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:excessive-parameter-list — maps to Dapr jobs API request body fields
class JobsHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    public function scheduleJob(
        string $name,
        mixed $data = null,
        ?string $schedule = null,
        ?string $dueTime = null,
        ?int $repeats = null,
        ?string $ttl = null,
        ?bool $overwrite = null,
        ?array $failurePolicy = null,
    ): void {
        $this->scheduleJobAsync($name, $data, $schedule, $dueTime, $repeats, $ttl, $overwrite, $failurePolicy)->wait(
            true,
        );
    }

    public function scheduleJobAsync(
        string $name,
        mixed $data = null,
        ?string $schedule = null,
        ?string $dueTime = null,
        ?int $repeats = null,
        ?string $ttl = null,
        ?bool $overwrite = null,
        ?array $failurePolicy = null,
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

        return $this->promiseHandler->handle($this->httpClient->postAsync('/v1.0/jobs/' . rawurlencode($name), [
            'body' => JsonHelper::encode($body),
        ]), static fn(ResponseInterface $response): null => null);
    }

    public function getJob(string $name): ?array
    {
        // @mago-expect analysis:mixed-return-statement — Guzzle PromiseInterface::wait() is typed as mixed.
        return $this->getJobAsync($name)->wait(true);
    }

    public function getJobAsync(string $name): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync('/v1.0/jobs/' . rawurlencode($name)),
            static fn(ResponseInterface $response): ?array => $response->getStatusCode() === 200
                ? self::decodeJob($response->getBody()->getContents())
                : null,
        );
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function decodeJob(string $json): ?array
    {
        // @mago-expect analysis:mixed-assignment — JSON decoding is mixed by contract; the result is narrowed below.
        $job = JsonHelper::decode($json);

        if (!is_array($job) && $job !== null) {
            throw new \TypeError('A decoded job must be an array or null.');
        }

        return $job;
    }

    public function deleteJob(string $name): void
    {
        $this->deleteJobAsync($name)->wait(true);
    }

    public function deleteJobAsync(string $name): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->deleteAsync('/v1.0/jobs/' . rawurlencode($name)),
            static fn(ResponseInterface $response): null => null,
        );
    }
}
