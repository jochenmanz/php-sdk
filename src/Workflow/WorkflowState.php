<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;

final readonly class WorkflowState
{
    // @mago-expect lint:excessive-parameter-list
    public function __construct(
        public string $instanceId,
        public string $workflowName,
        public WorkflowStatus $runtimeStatus,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $lastUpdatedAt,
        public array $properties = [],
    ) {}

    public function getInput(string $as = 'mixed'): mixed
    {
        return $this->decoded('dapr.workflow.input', $as);
    }

    public function getOutput(string $as = 'mixed'): mixed
    {
        return $this->decoded('dapr.workflow.output', $as);
    }

    public function getCustomStatus(): mixed
    {
        return $this->decoded('dapr.workflow.custom_status', 'mixed');
    }

    public function getFailureMessage(): ?string
    {
        $type = $this->property('dapr.workflow.failure.error_type');
        $message = $this->property('dapr.workflow.failure.error_message');
        if ($message === null) {
            return $type;
        }

        return $type !== null ? "{$type}: {$message}" : $message;
    }

    private function decoded(string $property, string $as): mixed
    {
        $raw = $this->property($property);
        if ($raw === null) {
            return null;
        }

        try {
            // @mago-expect analysis:mixed-assignment — a workflow's JSON payload; hydrated next
            $value = JsonHelper::decode($raw);
        } catch (\JsonException $failure) {
            // Written by the workflow worker (possibly another SDK); invalid JSON is a malformed response.
            throw new \Dapr\Exceptions\MalformedResponse(
                "The workflow's {$property} property is not valid JSON.",
                previous: $failure,
            );
        }

        return Hydrator::hydrate($as, $value);
    }

    /**
     * @return non-empty-string|null
     */
    private function property(string $key): ?string
    {
        return array_key_exists($key, $this->properties)
        && is_string($this->properties[$key])
        && $this->properties[$key] !== ''
            ? $this->properties[$key]
            : null;
    }
}
