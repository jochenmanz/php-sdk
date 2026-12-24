<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Channel;
use Dapr\Helpers\Internal\Environment;
use Dapr\Helpers\Internal\ErrorLogger;
use Dapr\Worker\Internal\AppTransport;
use Dapr\Worker\Internal\WorkerLimits;
use Dapr\Worker\Internal\WorkScope;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemLoop;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Long-running worker process executing an app's workflows and activities.
 *
 *     $registry = new Registry()
 *         ->workflow('Checkout', static function (WorkflowContext $context, array $order): string {
 *             return $context->callActivity('Charge', $order, as: 'string')->await();
 *         })
 *         ->activity('Charge', static fn(ActivityContext $context, array $order): string => 'receipt-1');
 *
 *     WorkflowWorker::inProcess($registry)->run();
 *
 * Connects to the sidecar via `DAPR_GRPC_ENDPOINT` or `DAPR_GRPC_PORT` (Dapr exposes workflow work-item streams
 * exclusively over gRPC). Requires no gRPC extension.
 */
final readonly class WorkflowWorker
{
    private function __construct(
        private WorkItemLoop $loop,
    ) {}

    /**
     * Executes work items inside this process.
     *
     * @param int $concurrency max concurrent work items (shared single thread: another item advances only while an
     *                         activity suspends on an SDK call)
     */
    public static function inProcess(
        Registry $registry,
        int $concurrency = 1,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
    ): self {
        return self::inScope(new WorkScope(), $registry, $concurrency, $sidecar, $logger);
    }

    /**
     * {@see inProcess()} for an app whose services have to be reset in between.
     *
     * @internal the commands of the framework bridges use this
     */
    public static function inScope(
        WorkScope $scope,
        Registry $registry,
        int $concurrency = 1,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
    ): self {
        $worker = self::with(new LocalExecutor($registry, $logger), $concurrency, $sidecar, $logger, $scope);
        $registry->handlers()->freeze();

        return $worker;
    }

    /**
     * Dispatches work items over HTTP to the app's web server, where workflows are registered via
     * {@see \Dapr\AppCallback\DaprAppBuilder::workflows()}. Install ext-curl for concurrent dispatch across web workers.
     *
     * @param string $url app base URL (e.g., `http://127.0.0.1:8080`)
     * @param int $concurrency max concurrent requests; keep below the app's PHP worker count
     * @param string|null $secret shared signing secret (defaults to `APP_API_TOKEN`)
     * @param float $timeout per-item execution timeout in seconds
     *
     * @throws InvalidArgumentException when no secret is configured
     */
    // @mago-expect lint:excessive-parameter-list — all arguments after URL are optional and named
    public static function dispatchingTo(
        string $url,
        int $concurrency = 8,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
        #[\SensitiveParameter]
        ?string $secret = null,
        float $timeout = 3600.0,
    ): self {
        $secret ??= Environment::get('APP_API_TOKEN');
        if ($secret === null || $secret === '') {
            throw new InvalidArgumentException(
                'Set APP_API_TOKEN on both the app and its worker: it authenticates dispatched work items',
            );
        }

        return self::with(
            new HttpExecutor(AppTransport::to($url, $timeout), $secret, $logger),
            $concurrency,
            $sidecar,
            $logger,
        );
    }

    /**
     * Runs until {@see stop()} is called or `SIGTERM`/`SIGINT` arrives (when `ext-pcntl` is installed).
     * In-flight work drains gracefully on the first signal; a follow-up signal half a second or more later terminates
     * immediately.
     *
     * Reconnects automatically on dropped connections. After five consecutive failures, rethrows the last error so a
     * process manager can restart the worker.
     *
     * @throws DaprException when the sidecar remains unreachable or rejects the API token
     * @throws IllegalStateTransition if the worker is already running
     */
    public function run(): void
    {
        $this->loop->run();
    }

    public function stop(): void
    {
        $this->loop->stop();
    }

    /** @internal the commands of the framework bridges use this */
    public function limit(WorkerLimits $limits): void
    {
        $this->loop->limit($limits);
    }

    private static function with(
        WorkItemExecutor $executor,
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
            new WorkItemLoop(
                static fn(): Channel => $executor instanceof HttpExecutor
                    ? Channel::open($sidecar)
                    : Channel::openForBlockingWork($sidecar, $logger),
                $executor,
                $concurrency,
                $logger,
                scope: $scope,
            ),
        );
    }
}
