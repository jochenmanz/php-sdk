<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Forwards callbacks to the app's web server, as the sidecar does.
 *
 * While the web server is down, for example during a restart, a callback waits here for it. An immediate error would make the
 * sidecar pass on one callback after the other, and some brokers forget an event after a failed delivery.
 *
 * @internal
 */
final readonly class RemoteApp implements RequestHandlerInterface
{
    /** Seconds between two attempts. */
    private const float PAUSE = 0.5;

    private GuzzleTransport $app;

    /**
     * @param float $timeout seconds one attempt may take, and seconds until the last attempt
     * @param bool $mayRepeat whether to repeat a request that the app may have received
     */
    public function __construct(
        string $url,
        private float $timeout,
        private LoggerInterface $logger = new NullLogger(),
        private bool $mayRepeat = false,
    ) {
        $this->app = AppTransport::to($url, $timeout, 'application/json');
    }

    /**
     * @throws DaprException when the app does not respond
     */
    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $lastAttempt = (hrtime(true) / 1e9) + $this->timeout - self::PAUSE;
        $isWaiting = false;
        while (true) {
            try {
                return $this->forward($request);
            } catch (DaprException $failure) {
                $status = $failure->getStatusCode() ?? 0;
                // A success whose body did not arrive completely is no answer.
                if ($status >= 300) {
                    return new Response($status, [], $failure->getResponseBody() ?? '');
                }
                // The worker's own questions about the app are GET requests. It repeats them itself, with a new connection.
                $canRepeat =
                    $request->getMethod() !== 'GET' && ($this->mayRepeat || $failure instanceof ConnectionFailed);
                if (!$canRepeat || (hrtime(true) / 1e9) >= $lastAttempt) {
                    throw new DaprException("The app did not respond: {$failure->getMessage()}", previous: $failure);
                }
            }
            if (!$isWaiting) {
                $isWaiting = true;
                $this->logger->warning('The app did not respond, trying again: {message}', [
                    'message' => $failure->getMessage(),
                    'exception' => $failure,
                ]);
            }
            Concurrent::delay(self::PAUSE);
        }
    }

    private function forward(ServerRequestInterface $request): ResponseInterface
    {
        return Await::on($this->app->request($request->getMethod(), $request->getUri()->getPath(), [
            'body' => (string) $request->getBody(),
            'headers' => $request->withoutHeader('Host')->getHeaders(),
        ]), $this->app);
    }
}
