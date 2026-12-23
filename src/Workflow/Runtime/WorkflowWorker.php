<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Channel;
use Dapr\Helpers\Internal\Environment;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A long-running process that serves the workflows and activities of an app.
 *
 *     $registry = new Registry()
 *         ->workflow('Checkout', static function (WorkflowContext $context, array $order): \Generator {
 *             return yield $context->callActivity('Charge', $order);
 *         })
 *         ->activity('Charge', static fn(ActivityContext $context, array $order): string => 'receipt-1');
 *
 *     WorkflowWorker::inProcess($registry)->run();
 *
 * It finds the sidecar's gRPC port through `DAPR_GRPC_ENDPOINT` or `DAPR_GRPC_PORT`. Workflows are the one part of Dapr
 * that a worker can only serve over gRPC; it needs no PHP extension for that.
 */
final readonly class WorkflowWorker
{
    private function __construct(
        private WorkItemLoop $loop,
    ) {}

    /**
     * Runs the work in this process.
     *
     * @param int $concurrency how many work items may be in progress at the same time. They share one thread: another
     *                         one proceeds only while an activity waits for a call of this SDK.
     */
    public static function inProcess(
        Registry $registry,
        int $concurrency = 1,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new NullLogger(),
    ): self {
        $registry->freeze();

        return self::with(new LocalExecutor($registry, $logger), $concurrency, $sidecar, $logger);
    }

    /**
     * Passes the work on to the app's web server, where the workflows are registered with
     * {@see \Dapr\AppCallback\DaprAppBuilder::workflows()}. Work items then run in parallel.
     *
     * @param string $url where the app is served, such as `http://127.0.0.1:8080`
     * @param int $concurrency how many requests may be open at the same time; keep it below the app's PHP workers
     * @param string|null $secret what proves to the app that a request comes from its worker; `APP_API_TOKEN` when null
     * @param float $timeout seconds one activity or workflow turn may take
     *
     * @throws InvalidArgumentException when there is no secret
     */
    // @mago-expect lint:excessive-parameter-list — everything after the URL is optional and named
    public static function dispatchingTo(
        string $url,
        int $concurrency = 8,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new NullLogger(),
        #[\SensitiveParameter]
        ?string $secret = null,
        float $timeout = 3600.0,
    ): self {
        $secret ??= Environment::get('APP_API_TOKEN');
        if ($secret === null) {
            throw new InvalidArgumentException(
                'Set APP_API_TOKEN for the app and its worker: it protects the work items',
            );
        }

        return self::with(new HttpExecutor($url, $secret, $timeout, $logger), $concurrency, $sidecar, $logger);
    }

    /**
     * The worker that a console command describes with its options.
     *
     * @throws InvalidArgumentException when the concurrency is no positive number
     *
     * @internal used by the framework bridges
     */
    public static function fromOptions(
        Registry $registry,
        mixed $dispatch,
        mixed $concurrency,
        LoggerInterface $logger,
    ): self {
        $url = is_string($dispatch) && $dispatch !== '' ? $dispatch : null;
        $limit = $concurrency === null ? null : filter_var($concurrency, FILTER_VALIDATE_INT);
        if ($limit === false) {
            throw new InvalidArgumentException('The concurrency must be a number');
        }

        return $url === null
            ? self::inProcess($registry, $limit ?? 1, logger: $logger)
            : self::dispatchingTo($url, $limit ?? 8, logger: $logger);
    }

    /**
     * Serves until {@see stop()}, or until `SIGTERM` or `SIGINT` where `ext-pcntl` is installed. The work in progress is
     * finished first; a second signal ends the process at once.
     *
     * A lost connection is opened again. After five failures in a row the last one is thrown, so a process manager can
     * restart the worker.
     *
     * @throws DaprException when the sidecar stays unreachable or refuses the API token
     * @throws IllegalStateTransition when the worker is running already
     */
    public function run(): void
    {
        $restore = $this->catchSignals();
        try {
            $this->loop->run();
        } finally {
            $restore();
        }
    }

    public function stop(): void
    {
        $this->loop->stop();
    }

    private static function with(
        WorkItemExecutor $executor,
        int $concurrency,
        ?SidecarConfig $sidecar,
        LoggerInterface $logger,
    ): self {
        if ($concurrency < 1) {
            throw new InvalidArgumentException('The concurrency must be at least 1');
        }
        $sidecar ??= SidecarConfig::fromEnvironment();

        return new self(
            new WorkItemLoop(static fn(): Channel => Channel::open($sidecar), $executor, $concurrency, $logger),
        );
    }

    /**
     * @return \Closure(): void puts the previous handlers back
     */
    private function catchSignals(): \Closure
    {
        if (!function_exists('pcntl_async_signals')) {
            return static function (): void {};
        }
        $async = pcntl_async_signals(true);
        $previous = [];
        foreach ([SIGTERM, SIGINT] as $signal) {
            /** @var callable|int $handler */
            $handler = pcntl_signal_get_handler($signal);
            $previous[$signal] = $handler;
            pcntl_signal($signal, function (int $signal): void {
                pcntl_signal($signal, SIG_DFL);
                $this->stop();
            });
        }

        return static function () use ($previous, $async): void {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            pcntl_async_signals($async);
        };
    }
}
