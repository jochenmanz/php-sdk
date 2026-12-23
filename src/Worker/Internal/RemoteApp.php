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
    /** Seconds until the second attempt. The pause doubles with each further one, up to the longest. */
    private const float FIRST_PAUSE = 0.5;
    private const float LONGEST_PAUSE = 5.0;

    /** What a proxy answers while the app behind it is down. After a 504, the app may still be working. */
    private const array PROXY_ERRORS = [502, 503];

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
        $giveUpAt = (hrtime(true) / 1e9) + $this->timeout;
        $pause = self::FIRST_PAUSE;
        while (true) {
            try {
                return $this->forward($request);
            } catch (DaprException $failure) {
                $left = $giveUpAt - (hrtime(true) / 1e9);
                if (!$this->canRepeat($request, $failure) || $left <= 0.0) {
                    return self::answerOf($failure);
                }
            }
            if ($pause === self::FIRST_PAUSE) {
                $this->logger->warning('The app did not respond, trying again: {message}', [
                    'message' => $failure->getMessage(),
                    'exception' => $failure,
                ]);
            }
            Concurrent::delay(min($pause, $left));
            $pause = min(2 * $pause, self::LONGEST_PAUSE);
        }
    }

    private function canRepeat(ServerRequestInterface $request, DaprException $failure): bool
    {
        // The worker's own questions about the app are GET requests. It repeats them itself, with a new connection.
        if ($request->getMethod() === 'GET') {
            return false;
        }
        $isAnswer = self::isAnswer($failure) && !in_array($failure->getStatusCode(), self::PROXY_ERRORS, true);

        return $failure instanceof ConnectionFailed || $this->mayRepeat && !$isAnswer;
    }

    /**
     * @throws DaprException when there was no answer
     */
    private static function answerOf(DaprException $failure): Response
    {
        return (
            self::isAnswer($failure)
                ? new Response($failure->getStatusCode() ?? 500, [], $failure->getResponseBody() ?? '')
                : throw new DaprException("The app did not respond: {$failure->getMessage()}", previous: $failure)
        );
    }

    /**
     * Whether the app has answered with an error. A success whose body did not arrive completely is no answer.
     */
    private static function isAnswer(DaprException $failure): bool
    {
        return ($failure->getStatusCode() ?? 0) >= 300;
    }

    private function forward(ServerRequestInterface $request): ResponseInterface
    {
        return Await::on($this->app->request($request->getMethod(), $request->getUri()->getPath(), [
            'body' => (string) $request->getBody(),
            'headers' => $request->withoutHeader('Host')->getHeaders(),
        ]), $this->app);
    }
}
