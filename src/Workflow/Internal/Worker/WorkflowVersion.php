<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

/**
 * Which code an instance runs: the version it started with, and the patches it has taken so far.
 *
 * The sidecar stores it with every turn. It stalls an instance whose worker reports other patches than the recorded ones,
 * so every answer has to repeat them in order, also when the workflow fails or is terminated.
 *
 * @internal
 */
final readonly class WorkflowVersion
{
    /**
     * @param ?string $name null for a workflow without versions
     * @param list<string> $patches in the order the workflow reached them
     */
    public function __construct(
        public ?string $name = null,
        public array $patches = [],
    ) {}

    /**
     * Reads what the sidecar recorded in earlier turns.
     *
     * @param list<array<string, mixed>> $events history events as decoded messages
     */
    public static function recordedIn(array $events): self
    {
        $name = null;
        $patches = [];
        foreach ($events as $event) {
            /** @var array{version?: array{name?: string, patches: list<string>}} $turn */
            $turn = $event['workflowStarted'] ?? [];
            $name = $turn['version']['name'] ?? $name;
            $patches = [...$patches, ...($turn['version']['patches'] ?? [])];
        }

        return new self($name, $patches);
    }

    /**
     * @return array{version?: array{name: ?string, patches: list<string>}} the field of `WorkflowResponse`
     */
    public function toMessage(): array
    {
        return (
            $this->name === null && $this->patches === []
                ? []
                : ['version' => ['name' => $this->name, 'patches' => $this->patches]]
        );
    }
}
