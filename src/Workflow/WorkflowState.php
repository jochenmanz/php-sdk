<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;

/**
 * A workflow instance as the sidecar reports it. The input, output, custom status and failure come from
 * `properties`, under the `dapr.workflow.*` keys.
 */
class WorkflowState
{
    // @mago-expect lint:excessive-parameter-list
    public function __construct(
        public readonly string $instanceId,
        public readonly string $workflowName,
        public readonly WorkflowStatus $runtimeStatus,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $lastUpdatedAt,
        public readonly array $properties = [],
    ) {}

    /**
     * The workflow's input, hydrated into `$as` (decoded JSON by default); null when it had none.
     */
    public function getInput(string $as = 'mixed'): mixed
    {
        return $this->decoded('dapr.workflow.input', $as);
    }

    /**
     * The value the workflow returned, hydrated into `$as` (decoded JSON by default); null until it completed.
     */
    public function getOutput(string $as = 'mixed'): mixed
    {
        return $this->decoded('dapr.workflow.output', $as);
    }

    /**
     * The custom status the workflow set, decoded; null when it set none.
     */
    public function getCustomStatus(): mixed
    {
        return $this->decoded('dapr.workflow.custom_status', 'mixed');
    }

    /**
     * Why the workflow failed, such as `TaskFailedException: card declined`; null unless it failed.
     */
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
            // Written by the workflow worker, possibly of another SDK: not JSON is a malformed answer, not a caller error
            throw new \Dapr\Exceptions\MalformedResponse(
                "The workflow's {$property} property is not JSON.",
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
