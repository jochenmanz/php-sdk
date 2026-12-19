<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Exceptions\TaskCancelled;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The job callback of the Dapr sidecar: `POST /job/{name}` when the scheduler triggers a job.
 *
 * Any `2xx` completes the trigger. `404` is logged by the sidecar and not retried, so a job without a handler answers
 * it. Every other status, a throwing handler (`500`) included, fails the trigger; whether it is retried depends on the
 * scheduler's failure policy.
 *
 * @internal
 */
final readonly class JobCallbacks
{
    /** @var array<string, JobRegistration> */
    private array $named;

    private ?JobRegistration $catchAll;

    /**
     * @param list<JobRegistration> $jobs
     *
     * @throws InvalidArgumentException when two handlers are registered for one job name, or two for every job, or a
     *                                  name cannot arrive as one path segment
     */
    public function __construct(
        array $jobs,
        private HandlerResolver $resolver,
        private JsonResponses $responses,
        private LoggerInterface $logger,
    ) {
        $named = [];
        $catchAll = null;
        foreach ($jobs as $job) {
            if ($job->name === null) {
                if ($catchAll !== null) {
                    throw new InvalidArgumentException('A catch-all job handler is already registered');
                }

                $catchAll = $job;

                continue;
            }

            if (!self::isSingleSegment($job->name)) {
                throw new InvalidArgumentException(
                    "Job name '{$job->name}' cannot be routed: the sidecar sends it unescaped as one path segment of /job/{name}",
                );
            }

            if (array_key_exists($job->name, $named)) {
                throw new InvalidArgumentException("A handler for job {$job->name} is already registered");
            }

            $named[$job->name] = $job;
        }

        $this->named = $named;
        $this->catchAll = $catchAll;
    }

    /**
     * @param array<string, string> $parameters the matched route's parameters; `name` is the percent-decoded job name
     *
     * @throws CallbackFailed when the handler throws or resolves to something that cannot handle the job
     */
    public function trigger(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $name = $parameters['name'];
        $job = $this->named[$name] ?? $this->catchAll;
        if ($job === null) {
            $this->logger->error('No handler is registered for job {job}', ['job' => $name]);

            return $this->responses->error(404, 'ERR_JOB_HANDLER_NOT_FOUND', "No handler for job {$name}");
        }

        // A job scheduled without data has an empty body; any other body is the JSON of its value, or its raw bytes.
        $body = (string) $request->getBody();
        $event = new JobEvent($name, $body === '' ? null : RequestBody::jsonOrRaw($body), $body);

        try {
            $job->dispatch($this->resolver, $event);
        } catch (TaskCancelled $cancelled) {
            // The caller's own decision, not a failure of the callback: it passes through unchanged
            throw $cancelled;
        } catch (Throwable $exception) {
            throw new CallbackFailed($exception);
        }

        return $this->responses->empty();
    }

    /**
     * Whether a job with this name reaches `/job/{name}` as the same single segment. The sidecar concatenates the name
     * onto the path unescaped, so `/` splits it, `?` and `#` cut it off, `%` is read as an escape, and `.`/`..` are
     * collapsed by servers. Go's URL parser rejects control characters.
     */
    private static function isSingleSegment(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..' && preg_match('/[\/%?#\x00-\x1f\x7f]/', $name) !== 1;
    }
}
