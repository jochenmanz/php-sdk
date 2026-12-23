<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Workflow\Runtime\HttpExecutor;
use Dapr\Workflow\Runtime\LocalExecutor;
use Dapr\Workflow\Runtime\WorkItemSignature;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Runs the work items that a {@see \Dapr\Workflow\Runtime\WorkflowWorker} passes on. The sidecar itself never calls this.
 *
 * @internal
 */
final readonly class WorkflowCallbacks
{
    /**
     * @param Closure(): (string|null) $secret read for each request, because a framework may set the environment late
     */
    public function __construct(
        private LocalExecutor $executor,
        #[\SensitiveParameter]
        private Closure $secret,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    /**
     * @throws MalformedRequest when the body is no work item
     * @throws Unauthorized when it does not come from the app's worker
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
            throw new MalformedRequest('The body is no workflow item', previous: $malformed);
        }

        return $result === null
            ? $this->responses->createResponse(204)
            : $this->responses
                ->createResponse(200)
                ->withHeader('Content-Type', 'application/protobuf')
                ->withHeader(HttpExecutor::KIND_HEADER, $result->kind->value)
                ->withBody($this->streams->createStream($result->message));
    }
}
