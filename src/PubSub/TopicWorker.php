<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Channel;
use Dapr\Helpers\Internal\ErrorLogger;
use Dapr\PubSub\Internal\TopicStreams;
use Dapr\Worker\Internal\RemoteApp;
use Dapr\Worker\Internal\StreamWorker;
use Dapr\Worker\Internal\WorkerLimits;
use Dapr\Worker\Internal\WorkScope;
use InvalidArgumentException;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Long-running worker process that receives events from the sidecar over streams, so that the app needs no port of its own.
 *
 * It takes the subscriptions from the app handler and passes each event to the same topic handlers as an HTTP delivery.
 * Connects to the sidecar via `DAPR_GRPC_ENDPOINT` or `DAPR_GRPC_PORT` and requires no PHP extension.
 *
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class TopicWorker
{
    private function __construct(
        private StreamWorker $worker,
    ) {}

    /**
     * Handles events inside this process.
     *
     * @param RequestHandlerInterface $app a {@see \Dapr\AppCallback\DaprAppHandler} with the subscriptions
     * @param int $concurrency max concurrent events per topic (shared single thread: another event advances only while a
     *                         handler suspends on an SDK call). No other event is handled while a handler blocks, so
     *                         pass long work on with {@see dispatchingTo()}.
     */
    public static function inProcess(
        RequestHandlerInterface $app,
        int $concurrency = 1,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
    ): self {
        return self::inScope(new WorkScope(), $app, $concurrency, $sidecar, $logger);
    }

    /**
     * {@see inProcess()} for an app whose services have to be reset in between.
     *
     * @internal the commands of the framework bridges use this
     */
    public static function inScope(
        WorkScope $scope,
        RequestHandlerInterface $app,
        int $concurrency = 1,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
    ): self {
        return self::with($app, $concurrency, $sidecar, $logger, $scope);
    }

    /**
     * Passes events on to the app's web server, which handles them in parallel, each in its own PHP worker.
     *
     * @param string $url app base URL (e.g., `http://127.0.0.1:8080`)
     * @param int $concurrency max concurrent requests per topic; keep the total below the app's PHP worker count
     * @param float $timeout seconds the app may take for one event. If it does not respond, the worker repeats the event for
     *                       as long before it asks the broker for another delivery.
     */
    public static function dispatchingTo(
        string $url,
        int $concurrency = 8,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
        float $timeout = 60.0,
    ): self {
        return self::with(new RemoteApp($url, $timeout, $logger, mayRepeat: true), $concurrency, $sidecar, $logger);
    }

    /**
     * Runs until {@see stop()} is called or `SIGTERM`/`SIGINT` arrives (when `ext-pcntl` is installed). Events being
     * handled are finished and confirmed first; the broker redelivers the others.
     *
     * Reconnects automatically on dropped connections. After five consecutive failures, rethrows the last error so a
     * process manager can restart the worker.
     *
     * @throws InvalidArgumentException when a subscription has routing rules, which Dapr does not evaluate for streams
     * @throws DaprException when the app declares no subscriptions, or the sidecar remains unreachable or rejects them
     * @throws IllegalStateTransition if the worker is already running
     */
    public function run(): void
    {
        $this->worker->run();
    }

    public function stop(): void
    {
        $this->worker->stop();
    }

    /** @internal the commands of the framework bridges use this */
    public function limit(WorkerLimits $limits): void
    {
        $this->worker->limits = $limits;
    }

    private static function with(
        RequestHandlerInterface $app,
        int $concurrency,
        ?SidecarConfig $sidecar,
        LoggerInterface $logger,
        WorkScope $scope = new WorkScope(),
    ): self {
        if ($concurrency < 1) {
            throw new InvalidArgumentException('The concurrency must be at least 1');
        }
        $sidecar ??= SidecarConfig::fromEnvironment();

        return new self(
            new StreamWorker(
                'topic',
                static fn(): Channel => $app instanceof RemoteApp
                    ? Channel::open($sidecar)
                    : Channel::openForBlockingWork($sidecar, $logger),
                new TopicStreams($app, $concurrency, $logger, scope: $scope),
                $logger,
            ),
        );
    }
}
