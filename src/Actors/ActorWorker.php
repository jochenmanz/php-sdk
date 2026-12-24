<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActorStream;
use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Channel;
use Dapr\Helpers\Internal\ErrorLogger;
use Dapr\Worker\Internal\RemoteApp;
use Dapr\Worker\Internal\StreamWorker;
use Dapr\Worker\Internal\WorkerLimits;
use Dapr\Worker\Internal\WorkScope;
use InvalidArgumentException;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Long-running worker process that hosts actors over a stream, so that the app needs no port of its own.
 *
 * It takes the actor types and their settings from the app handler and passes each call, timer and reminder to the same
 * actors as an HTTP callback. Connects to the sidecar via `DAPR_GRPC_ENDPOINT` or `DAPR_GRPC_PORT` and requires no PHP
 * extension.
 *
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class ActorWorker
{
    /** High, because actors that call each other need several turns at once: too low a limit would block them all. */
    private const int CONCURRENCY = 64;

    private function __construct(
        private StreamWorker $worker,
    ) {}

    /**
     * Runs the actors inside this process.
     *
     * @param RequestHandlerInterface $app a {@see \Dapr\AppCallback\DaprAppHandler} with the actors
     * @param int $concurrency max concurrent turns. They share one thread: another turn advances only while an actor
     *                         suspends on an SDK call. An actor that calls another one of this process needs a second turn,
     *                         so leave room for the longest chain of calls.
     */
    public static function inProcess(
        RequestHandlerInterface $app,
        int $concurrency = self::CONCURRENCY,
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
        int $concurrency = self::CONCURRENCY,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
    ): self {
        return self::with($app, $concurrency, $sidecar, $logger, $scope);
    }

    /**
     * Passes turns on to the app's web server, which runs them in parallel, each in its own PHP worker.
     *
     * @param string $url app base URL (e.g., `http://127.0.0.1:8080`)
     * @param int $concurrency max concurrent requests. Keep it above the app's PHP worker count: a turn that waits for
     *                         another actor of the app counts too, and the web server queues what it cannot start yet.
     * @param float $timeout seconds one turn may take. For as long, a call waits for a web server that is down.
     */
    public static function dispatchingTo(
        string $url,
        int $concurrency = self::CONCURRENCY,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
        float $timeout = 60.0,
    ): self {
        return self::with(new RemoteApp($url, $timeout, $logger), $concurrency, $sidecar, $logger);
    }

    /**
     * Runs until {@see stop()} is called or `SIGTERM`/`SIGINT` arrives (when `ext-pcntl` is installed). Running turns are
     * finished first.
     *
     * Reconnects automatically on dropped connections. After five consecutive failures, rethrows the last error so a
     * process manager can restart the worker.
     *
     * @throws DaprException when the app hosts no actors, or the sidecar remains unreachable or rejects them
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
                'actor',
                static fn(): Channel => $app instanceof RemoteApp
                    ? Channel::open($sidecar)
                    : Channel::openForBlockingWork($sidecar, $logger),
                new ActorStream($app, $concurrency, $logger, scope: $scope),
                $logger,
            ),
        );
    }
}
