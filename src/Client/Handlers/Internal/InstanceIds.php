<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Client\Internal\Transport\RpcTransport;
use Dapr\Exceptions\MalformedResponse;

/**
 * The IDs of all workflow instances, fetched page by page.
 *
 * @implements \IteratorAggregate<int, string>
 *
 * @internal
 */
final readonly class InstanceIds implements \IteratorAggregate
{
    public function __construct(
        private RpcTransport $rpc,
        private string $prefix,
        private int $pageSize,
    ) {}

    /**
     * @return \Generator<int, string>
     */
    #[\Override]
    public function getIterator(): \Generator
    {
        $seen = [];
        $next = '';
        do {
            /** @var array{instanceIds: list<string>, continuationToken?: string} $page */
            $page = $this->rpc->call('TaskHubSidecarService/ListInstanceIDs', [
                'instanceIdPrefix' => $this->prefix === '' ? null : $this->prefix,
                'pageSize' => $this->pageSize,
                'continuationToken' => $next === '' ? null : $next,
            ]);
            foreach ($page['instanceIds'] as $instanceId) {
                // Dapr 1.19 ignores the prefix, so it is applied here as well.
                if (!str_starts_with($instanceId, $this->prefix)) {
                    continue;
                }
                yield $instanceId;
            }
            $next = $page['continuationToken'] ?? '';
            if (array_key_exists($next, $seen)) {
                throw new MalformedResponse('The sidecar returned the same page of workflow instances twice');
            }
            $seen[$next] = true;
        } while ($next !== '');
    }
}
