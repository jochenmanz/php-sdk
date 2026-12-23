<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\Grpc\Internal\MalformedMessage;
use Dapr\Workflow\Runtime\HttpExecutor;
use Dapr\Workflow\Runtime\WorkItemExecutor;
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
    public function __construct(
        private WorkItemExecutor $executor,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    /**
     * @throws MalformedRequest when the body is no work item
     */
    public function execute(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $result = $this->executor->execute((string) $request->getBody());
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
