<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemKind;
use Dapr\Workflow\Internal\Worker\WorkItemLoop;
use Dapr\Workflow\Registry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

abstract class WorkflowWorkerTestCase extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    protected const string HELLO = '/TaskHubSidecarService/Hello';

    protected const string GET_WORK_ITEMS = '/TaskHubSidecarService/GetWorkItems';

    /** @var list<array<string, mixed>> results reported to the sidecar */
    protected array $reported = [];

    protected ?WorkItemLoop $loop = null;

    /**
     * @param list<GrpcServer> $sidecars one for each connection
     */
    protected function serve(Registry $registry, array $sidecars, ?int $stopAfter = null, int $concurrency = 1): void
    {
        $this->stopAfter = $stopAfter;
        $this->loop = $this->loop($registry, $sidecars, $concurrency);
        $this->loop->run();
    }

    protected ?int $stopAfter = null;

    /** @var list<GrpcServer> kept alive, because the scheduler holds its tickers weakly */
    protected array $sidecars = [];

    /**
     * @param list<GrpcServer> $sidecars
     */
    protected function loop(Registry|WorkItemExecutor $work, array $sidecars, int $concurrency = 1): WorkItemLoop
    {
        $this->sidecars = $sidecars;

        return new WorkItemLoop(
            static function () use (&$sidecars): Channel {
                $next = array_shift($sidecars);

                return $next === null
                    ? throw new SidecarUnavailable('no sidecar')
                    : new Channel($next->client);
            },
            $work instanceof Registry ? new LocalExecutor($work, new NullLogger()) : $work,
            $concurrency,
            new NullLogger(),
            firstDelayMs: 2,
        );
    }

    /**
     * @param list<string> $items
     * @param int $refuseFirst gRPC status code returned for the first reported result
     */
    protected function sidecar(array $items, int $refuseFirst = 0, ?int $stopAfter = null, string $reason = 'refused'): GrpcServer
    {
        $this->stopAfter = $stopAfter;

        return new GrpcServer(function (GrpcServer $server, int $stream, string $path, string $message) use (
            $items,
            &$refuseFirst,
            $reason,
        ): void {
            if ($path === self::GET_WORK_ITEMS) {
                $server->respond($stream, ...$items);

                return;
            }
            if ($path !== self::HELLO && $refuseFirst !== 0) {
                [$status, $refuseFirst] = [$refuseFirst, 0];
                $server->end($stream, $status, $reason);

                return;
            }
            if ($path !== self::HELLO) {
                $this->reported[] = new Codec()->decode(WorkItemKind::Activity->message(), $message);
            }
            self::answer($server, $stream);
            if (count($this->reported) === $this->stopAfter) {
                $this->loop?->stop();
            }
        });
    }

    protected static function answer(GrpcServer $server, int $stream): void
    {
        $server->respond($stream, '');
        $server->end($stream);
    }

    protected static function activity(string $name, int $taskId, ?string $input = null): string
    {
        return new Codec()->encode('WorkItem', [
            'activityRequest' => [
                'name' => $name,
                'taskId' => $taskId,
                'input' => $input === null ? null : ['value' => $input],
            ],
            'completionToken' => "token-{$taskId}",
        ]);
    }
}
