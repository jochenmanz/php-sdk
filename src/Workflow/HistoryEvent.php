<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;

/**
 * One recorded step of a workflow instance, returned by
 * {@see \Dapr\Client\Handlers\WorkflowHandler::getHistory()}.
 */
final readonly class HistoryEvent
{
    /**
     * @internal
     *
     * @param int $id sequence ID of a scheduled activity, child workflow or timer; `-1` for events without one
     * @param string $type event name in the Dapr history, such as `taskScheduled`, `taskCompleted`, `taskFailed`,
     *                     `childWorkflowInstanceCreated`, `timerCreated`, `timerFired`, `eventRaised`,
     *                     `executionStarted` or `executionCompleted`; `unknown` for types this SDK does not know
     * @param ?string $name name of the workflow, activity or external event
     * @param ?int $scheduledId {@see $id} of the scheduling event that a completion, failure or fired timer belongs to
     * @param ?string $failure error type and message of a failed step
     */
    // @mago-expect lint:excessive-parameter-list — the fields that history events share
    public function __construct(
        public int $id,
        public string $type,
        public \DateTimeImmutable $timestamp,
        public ?string $name = null,
        public ?int $scheduledId = null,
        public ?string $failure = null,
        private ?string $input = null,
        private ?string $result = null,
    ) {}

    /**
     * Input of a started workflow or scheduled step, or the payload of an external event.
     *
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null)))))) `null` for an event without one
     *
     * @throws \InvalidArgumentException when it does not fit `$as`
     * @throws MalformedResponse when the recorded payload is not valid JSON
     */
    public function getInput(string $as = 'mixed'): mixed
    {
        return self::hydrate($this->input, $as);
    }

    /**
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null)))))) `null` for an event without one
     *
     * @throws \InvalidArgumentException when it does not fit `$as`
     * @throws MalformedResponse when the recorded payload is not valid JSON
     */
    public function getResult(string $as = 'mixed'): mixed
    {
        return self::hydrate($this->result, $as);
    }

    private static function hydrate(?string $json, string $as): mixed
    {
        if ($json === null || $json === '') {
            return null;
        }
        try {
            // @mago-expect analysis:mixed-assignment — a workflow's JSON payload; hydrated next
            $value = JsonHelper::decode($json);
        } catch (\JsonException $failure) {
            throw new MalformedResponse('The recorded workflow payload is not valid JSON.', previous: $failure);
        }

        return Hydrator::hydrate($as, $value);
    }
}
