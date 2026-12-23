<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection\Internal;

use Dapr\AppCallback\AppCallbacks;
use Dapr\Workflow\Registry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
final class WorkflowDefinition
{
    private function __construct() {}

    /**
     * @param array<string, non-empty-array<array-key, string>> $workflows service IDs by name and version
     * @param array<string, string> $activities service IDs by name
     *
     * @return list<string> the service IDs, which the handler locator must know
     */
    public static function configure(ContainerBuilder $container, array $workflows, array $activities): array
    {
        $registry = $container->getDefinition(Registry::class);
        foreach ($workflows as $name => $versions) {
            $registry->addMethodCall('versionedWorkflow', [$name, $versions]);
        }
        foreach ($activities as $name => $handler) {
            $registry->addMethodCall('activity', [$name, $handler]);
        }
        $handlers = [
            ...array_merge(...array_map(array_values(...), array_values($workflows))),
            ...array_values($activities),
        ];
        // Only an app that has workflows gets the route a dispatching worker calls
        if ($handlers !== []) {
            $container->getDefinition(AppCallbacks::class)->addMethodCall('workflows', [new Reference(Registry::class)]);
        }

        return $handlers;
    }
}
