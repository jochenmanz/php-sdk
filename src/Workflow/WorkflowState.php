<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;

final readonly class WorkflowState
{
    /**
     * @internal
     *
     * @param array<array-key, mixed> $properties what Dapr reports besides, such as `dapr.workflow.output`
     */
    // @mago-expect lint:excessive-parameter-list
    public function __construct(
        public string $instanceId,
        public string $workflowName,
        public WorkflowStatus $runtimeStatus,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $lastUpdatedAt,
        /** @internal */
        public array $properties = [],
    ) {}

    /**
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null)))))) `null` when Dapr has recorded none
     *
     * @throws \InvalidArgumentException when it does not fit `$as`
     * @throws \Dapr\Exceptions\MalformedResponse when it is not valid JSON
     */
    public function getInput(string $as = 'mixed'): mixed
    {
        return $this->decoded('dapr.workflow.input', $as);
    }

    /**
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null)))))) `null` when Dapr has recorded none, as for a workflow that is still running
     *
     * @throws \InvalidArgumentException when it does not fit `$as`
     * @throws \Dapr\Exceptions\MalformedResponse when it is not valid JSON
     */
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
