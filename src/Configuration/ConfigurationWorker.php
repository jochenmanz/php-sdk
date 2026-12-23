<?php

declare(strict_types=1);

namespace Dapr\Configuration;

use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Client\DaprClient;
use Dapr\Client\SidecarConfig;
use Dapr\Configuration\Internal\ConfigurationStream;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Channel;
use Dapr\Worker\Internal\StreamWorker;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Keeps a long-running process up to date with a configuration store, without a port of its own.
 *
 * `$onUpdate` first receives the current values and then every change. After a reconnect it receives the current values
 * again, because changes may have been missed meanwhile, so the callback must tolerate values it already knows.
 *
 * Connects to the sidecar via `DAPR_GRPC_ENDPOINT` or `DAPR_GRPC_PORT` and requires no PHP extension.
 */
final readonly class ConfigurationWorker
{
    private StreamWorker $worker;

    /**
     * @param callable(ConfigurationUpdate): mixed $onUpdate runs in this process, one update at a time; an exception is
     *                                                       logged, and the update is not delivered again
     * @param list<string> $keys omit to receive every key of the store
     * @param array<string, string> $metadata passed to the configuration store
     * @param ?DaprClient $client reads the current values; created from the environment when omitted
     */
    // @mago-expect lint:excessive-parameter-list — everything after the callback is optional and named
    public function __construct(
        string $storeName,
        callable $onUpdate,
        array $keys = [],
        array $metadata = [],
        ?DaprClient $client = null,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new NullLogger(),
    ) {
        if ($storeName === '') {
            throw new InvalidArgumentException('A configuration worker needs a store name');
        }
        $sidecar ??= SidecarConfig::fromEnvironment();
        $this->worker = new StreamWorker(
            'configuration',
            static fn(): Channel => Channel::open($sidecar),
            new ConfigurationStream(
                ['store_name' => $storeName, 'keys' => $keys, 'metadata' => $metadata],
                $onUpdate(...),
                ($client ?? DaprClient::create())->configuration,
                $logger,
            ),
            $logger,
        );
    }

    /**
     * Runs until {@see stop()} is called or `SIGTERM`/`SIGINT` arrives (when `ext-pcntl` is installed). An update being
     * applied is finished first.
     *
     * Reconnects automatically on dropped connections. After five consecutive failures, rethrows the last error so a
     * process manager can restart the worker.
     *
     * @throws DaprException when the sidecar remains unreachable or rejects the subscription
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
}
