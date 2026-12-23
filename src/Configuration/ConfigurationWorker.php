<?php

declare(strict_types=1);

namespace Dapr\Configuration;

use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Client\DaprClient;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Configuration\Internal\ConfigurationStream;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\Internal\Channel;
use Dapr\Helpers\Internal\ErrorLogger;
use Dapr\Worker\Internal\StreamWorker;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Keeps a long-running process up to date with a configuration store, without a port of its own.
 *
 * `$onUpdate` first receives the current values and then every change. The worker also compares the store with what the
 * callback has applied, after every connection and from then on regularly, because Dapr does not report every change. The
 * callback then receives the differences.
 *
 * Uses the gRPC port of the sidecar (`DAPR_GRPC_ENDPOINT` or `DAPR_GRPC_PORT`) for the changes and its HTTP port
 * (`DAPR_HTTP_ENDPOINT` or `DAPR_HTTP_PORT`) to read the values. Requires no PHP extension.
 */
final readonly class ConfigurationWorker
{
    private StreamWorker $worker;

    /**
     * @param callable(ConfigurationUpdate): mixed $onUpdate runs in this process, one update at a time; an exception is
     *                                                       logged, and the next comparison repeats the update
     * @param list<string> $keys omit to receive every key of the store
     * @param array<string, string> $metadata passed to the configuration store
     * @param ?DaprClient $client reads the values; when omitted, one for `$sidecar` is created
     * @param float $compareEvery seconds between two comparisons with the store
     */
    // @mago-expect lint:excessive-parameter-list — everything after the callback is optional and named
    public function __construct(
        string $storeName,
        callable $onUpdate,
        array $keys = [],
        array $metadata = [],
        ?DaprClient $client = null,
        ?SidecarConfig $sidecar = null,
        LoggerInterface $logger = new ErrorLogger(),
        float $compareEvery = 60.0,
    ) {
        if ($storeName === '') {
            throw new InvalidArgumentException('A configuration worker needs a store name');
        }
        if ($compareEvery <= 0.0) {
            throw new InvalidArgumentException('The time between two comparisons must be positive');
        }
        $sidecar ??= SidecarConfig::fromEnvironment();
        $this->worker = new StreamWorker(
            'configuration',
            static fn(): Channel => Channel::open($sidecar),
            new ConfigurationStream(
                ['store_name' => $storeName, 'keys' => $keys, 'metadata' => $metadata],
                $onUpdate(...),
                $client->configuration ?? new ConfigurationHandler(new GuzzleTransport(DaprHttpClient::forSidecar(
                    $sidecar,
                ))),
                $logger,
                $compareEvery,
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
