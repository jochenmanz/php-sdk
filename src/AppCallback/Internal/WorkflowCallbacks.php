<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Dapr\Exceptions\Internal\MalformedRequest;
use Dapr\Exceptions\Internal\Unauthorized;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemSignature;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Executes workflow work items dispatched by a {@see \Dapr\Workflow\WorkflowWorker}. Not called by the sidecar.
 *
 * @internal
 */
final readonly class WorkflowCallbacks
{
    /**
     * @param Closure(): (string|null) $secret evaluated per request in case a framework populates env vars late
     */
    public function __construct(
        private LocalExecutor $executor,
        #[\SensitiveParameter]
        private Closure $secret,
    ) {}

    /**
     * @throws MalformedRequest when the body is not a valid workflow work item
     * @throws Unauthorized when the request signature does not match the worker secret
     */
    public function execute(ServerRequestInterface $request): ResponseInterface
    {
        $workItem = (string) $request->getBody();
        $secret = ($this->secret)();
        $signature = $request->getHeaderLine(WorkItemSignature::HEADER);
        if ($secret === null || !WorkItemSignature::matches($signature, $workItem, $secret)) {
            throw new Unauthorized();
        }

        try {
            $result = $this->executor->execute($workItem);
        } catch (MalformedMessage $malformed) {
            throw new MalformedRequest('The request body is not a valid workflow work item', previous: $malformed);
        }

        return (
            $result === null
                ? new Response(204)
                : new Response(
                    200,
                    ['Content-Type' => 'application/protobuf', HttpExecutor::KIND_HEADER => $result->kind->value],
                    $result->message,
                )
        );
    }

    /**
     * @return array<string, mixed> without the closure, which holds the secret
     */
    public function __debugInfo(): array
    {
        return ['executor' => $this->executor];
    }
}
