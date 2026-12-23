<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Await;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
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

    private const int ATTEMPTS = 5;

    private GuzzleTransport $app;

    /**
     * @param string $url where the app is served, such as `http://127.0.0.1:8080`
     */
    public function __construct(
        string $url,
        #[SensitiveParameter]
        ?string $appToken,
        private LoggerInterface $logger,
    ) {
        $polled = HandlerStacks::curlUsable();
        $this->app = new GuzzleTransport(new Client([
            'base_uri' => rtrim($url, '/'),
            'allow_redirects' => false,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'headers' => [
                'Content-Type' => 'application/protobuf',
                ...($appToken === null ? [] : ['dapr-api-token' => $appToken]),
            ],
            'handler' => $polled
                ? HandlerStacks::polled(null, 0, self::SELECT_TIMEOUT)
                : HandlerStacks::unpolled(null, 0),
            GuzzleTransport::POLLED_OPTION => $polled,
        ]));
    }

    /**
     * Repeats a request the app did not answer properly, such as during a deployment.
     *
     * @throws DaprException when the app does not recover; the sidecar then hands the item out again
     */
    #[\Override]
    public function execute(string $workItem): ?WorkItemResult
    {
        $attempt = 1;
        while (true) {
            try {
                return self::result($this->post($workItem));
            } catch (DaprException $failure) {
                $this->logger->warning('The app did not take a workflow item ({attempt}): {message}', [
                    'attempt' => $attempt,
                    'message' => $failure->getMessage(),
                    'exception' => $failure,
                ]);
                if ($attempt === self::ATTEMPTS) {
                    throw $failure;
                }
            }
            Concurrent::delay(0.25 * (2 ** $attempt));
            $attempt++;
        }
    }

    private function post(string $workItem): ResponseInterface
    {
        return Await::on($this->app->request('POST', self::PATH, ['body' => $workItem]), $this->app);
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
