<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;
use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Await;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Codec;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

/**
 * Hands work items to the app over HTTP, where {@see \Dapr\AppCallback\DaprAppHandler} runs them. Each one is a request
 * of its own, so they run in parallel in the app's web workers, with the app's own set-up and limits.
 *
 * @internal
 */
final readonly class HttpExecutor implements WorkItemExecutor
{
    public const string PATH = '/dapr/workflow/work-item';

    /** Response header with the {@see WorkItemKind} of the result. */
    public const string KIND_HEADER = 'dapr-work-item';

    private const float CONNECT_TIMEOUT = 5.0;

    /** Seconds one scheduler round may wait for an answer; the sidecar's stream waits in the same round. */
    private const float SELECT_TIMEOUT = 0.002;

    private const float LONGEST_DELAY = 30.0;

    /** How often an activity may crash the app before it counts as failed. */
    private const int CRASHES = 5;

    private GuzzleTransport $app;

    /**
     * @param string $url where the app is served, such as `http://127.0.0.1:8080`
     * @param float $timeout seconds one work item may take
     */
    public function __construct(
        string $url,
        #[SensitiveParameter]
        private string $secret,
        float $timeout,
        private LoggerInterface $logger,
    ) {
        $polled = HandlerStacks::curlUsable();
        $this->app = new GuzzleTransport(new Client([
            'base_uri' => rtrim($url, '/'),
            'allow_redirects' => false,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => $timeout,
            'headers' => ['Content-Type' => 'application/protobuf', 'dapr-api-token' => $secret],
            'handler' => $polled
                ? HandlerStacks::polled(null, 0, self::SELECT_TIMEOUT)
                : HandlerStacks::unpolled(null, 0),
            GuzzleTransport::POLLED_OPTION => $polled,
        ]));
    }

    /**
     * An app that cannot be reached, such as during a deployment, is asked until it answers: neither the workflow nor the
     * activity is at fault. Only an activity that keeps crashing the app fails, so that the workflow can react.
     */
    #[\Override]
    public function execute(string $workItem, Closure $isWanted): ?WorkItemResult
    {
        $attempt = 0;
        $crashes = 0;
        while (true) {
            $attempt++;
            try {
                return self::result($this->post($workItem));
            } catch (DaprException $failure) {
                $crashes += $failure->getStatusCode() === 500 ? 1 : 0;
                $this->logger->warning('The app did not execute a workflow item ({attempt}): {message}', [
                    'attempt' => $attempt,
                    'message' => $failure->getMessage(),
                    'exception' => $failure,
                ]);
                $failed = $crashes >= self::CRASHES ? self::crashed($workItem, $failure) : null;
                if ($failed !== null) {
                    return $failed;
                }
                if (!$isWanted()) {
                    throw $failure;
                }
            }
            self::pause(min(0.25 * (2 ** min($attempt, 10)), self::LONGEST_DELAY), $isWanted);
        }
    }

    /**
     * @param Closure(): bool $isWanted
     */
    private static function pause(float $seconds, Closure $isWanted): void
    {
        for ($left = $seconds; $left > 0 && $isWanted(); $left -= 0.1) {
            Concurrent::delay(min(0.1, $left));
        }
    }

    /**
     * The failure of an activity. A workflow gets none: it would end for good over what may be a bug in one deployment.
     */
    private static function crashed(string $workItem, DaprException $failure): ?WorkItemResult
    {
        /** @var array{activityRequest?: array{taskId: int, workflowInstance?: array{instanceId: string}}, completionToken: string} $item */
        $item = new Codec()->decode('WorkItem', $workItem);
        $activity = $item['activityRequest'] ?? null;

        return (
            $activity === null
                ? null
                : WorkItemResult::failed(
                    WorkItemKind::Activity,
                    [
                        'instanceId' => $activity['workflowInstance']['instanceId'] ?? '',
                        'taskId' => $activity['taskId'],
                        'completionToken' => $item['completionToken'],
                    ],
                    new FailureDetails(
                        'AppCrashed',
                        "The app failed to execute the activity: {$failure->getMessage()}",
                    ),
                )
        );
    }

    private function post(string $workItem): ResponseInterface
    {
        return Await::on($this->app->request('POST', self::PATH, [
            'body' => $workItem,
            'headers' => [WorkItemSignature::HEADER => WorkItemSignature::of($workItem, $this->secret)],
        ]), $this->app);
    }

    private static function result(ResponseInterface $response): ?WorkItemResult
    {
        if ($response->getStatusCode() === 204) {
            return null;
        }
        $kind = WorkItemKind::tryFrom($response->getHeaderLine(self::KIND_HEADER));

        return $kind === null
            ? throw new DaprException('The answer is no workflow result. Does the app register its workflows?')
            : new WorkItemResult($kind, (string) $response->getBody());
    }
}
