<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Closure;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Codec;
use Dapr\Helpers\Internal\Secret;
use Dapr\Worker\Internal\AppTransport;
use Dapr\Workflow\FailureDetails;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

/**
 * Dispatches work items over HTTP to {@see \Dapr\AppCallback\DaprAppHandler} so each runs in its own web worker
 * request with the app's normal runtime setup and limits.
 *
 * @internal
 */
final readonly class HttpExecutor implements WorkItemExecutor
{
    public const string PATH = '/dapr/workflow/work-item';

    /** Response header with the {@see WorkItemKind} of the result. */
    public const string KIND_HEADER = 'dapr-work-item';

    private const float LONGEST_DELAY = 30.0;

    private const int MAX_ATTEMPTS = 5;

    private GuzzleTransport $app;

    /**
     * @param string $url where the app is served, such as `http://127.0.0.1:8080`
     * @param string $secret signs the work items; the app must know it too
     * @param float $timeout seconds one work item may take
     * @param float $firstDelay seconds until the second attempt; the pause doubles with each further one
     */
    public function __construct(
        string $url,
        #[SensitiveParameter]
        private string $secret,
        float $timeout,
        private LoggerInterface $logger,
        private float $firstDelay = 0.5,
    ) {
        $this->app = AppTransport::to($url, $timeout, 'application/protobuf');
    }

    /**
     * Bound each dispatch so an unreachable or misconfigured app cannot hold a slot forever.
     */
    #[\Override]
    public function execute(string $workItem, Closure $isWanted): ?WorkItemResult
    {
        $address = WorkItemAddress::from(WorkItemAddress::decode(new Codec(), $workItem));
        if ($address === null) {
            return null;
        }
        $attempt = 0;
        $crashes = 0;
        while (true) {
            $attempt++;
            try {
                return $address->response($this->post($workItem));
            } catch (DaprException $failure) {
                $refusal = self::refusal($address, $failure);
                if ($refusal !== null) {
                    return $refusal;
                }
            }
            $this->logger->warning('The app did not execute a workflow item ({attempt}): {message}', [
                'attempt' => $attempt,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);
            $crashes += $failure->getStatusCode() === 500 ? 1 : 0;
            if ($attempt === self::MAX_ATTEMPTS) {
                return self::afterLastAttempt($address, $failure, $crashes);
            }
            self::pause(min($this->firstDelay * (2 ** ($attempt - 1)), self::LONGEST_DELAY), $isWanted);
            if (!$isWanted()) {
                throw $failure;
            }
        }
    }

    /**
     * The answer to a failure that another attempt would only repeat; null when it is worth one.
     *
     * @throws DispatchFailure when the app does not accept work items at all
     */
    private static function refusal(WorkItemAddress $address, DaprException $failure): ?WorkItemResult
    {
        $status = $failure->getStatusCode();
        if ($status === 413) {
            return $address->failed(
                new FailureDetails('RequestTooLarge', 'The app refused the work item size', isNonRetriable: true),
            );
        }

        return DispatchFailure::isPermanent($status) ? throw new DispatchFailure($failure, permanent: true) : null;
    }

    /**
     * What is left to do after the last attempt: an activity has crashed, and so fails, if the app answered
     * every attempt with HTTP 500.
     *
     * @throws DispatchFailure in all other cases
     */
    private static function afterLastAttempt(
        WorkItemAddress $address,
        DaprException $failure,
        int $crashes,
    ): WorkItemResult {
        if ($crashes === self::MAX_ATTEMPTS && $address->kind === WorkItemKind::Activity) {
            return $address->failed(
                new FailureDetails('AppCrashed', "The app failed to execute the activity: {$failure->getMessage()}"),
            );
        }

        throw new DispatchFailure($failure, permanent: $failure instanceof InvalidDispatchResponse);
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

    private function post(string $workItem): ResponseInterface
    {
        return Await::on($this->app->request('POST', self::PATH, [
            'body' => $workItem,
            'headers' => [WorkItemSignature::HEADER => WorkItemSignature::of($workItem, $this->secret)],
        ]), $this->app);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [...get_object_vars($this), 'secret' => Secret::hide($this->secret)];
    }
}
