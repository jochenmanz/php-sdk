<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Another Dapr app that runs a task of the workflow.
 *
 * @internal
 */
final readonly class TargetApp
{
    private function __construct(
        public string $appId,
        public ?string $namespace,
    ) {}

    /**
     * @return self|null null for the workflow's own app
     *
     * @throws \InvalidArgumentException when an ID is empty or a namespace comes without an app
     */
    public static function of(?string $appId, ?string $namespace): ?self
    {
        if ($appId === '' || $namespace === '') {
            throw new \InvalidArgumentException('The app ID and the namespace must not be empty.');
        }
        if ($appId === null) {
            return $namespace === null
                ? null
                : throw new \InvalidArgumentException('A namespace needs an app ID as well.');
        }

        return new self($appId, $namespace);
    }

    /**
     * @return array{targetAppID: string, targetAppNamespace: ?string} a `TaskRouter`; the sidecar adds the source
     */
    public function toMessage(): array
    {
        return ['targetAppID' => $this->appId, 'targetAppNamespace' => $this->namespace];
    }
}
