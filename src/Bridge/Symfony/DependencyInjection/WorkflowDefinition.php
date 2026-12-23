<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Dapr\AppCallback\AppCallbacks;
use Dapr\Workflow\Runtime\Registry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
final class WorkflowDefinition
{
    private function __construct() {}

    /**
     * @param array<string, string> $workflows service IDs by name
     * @param array<string, string> $activities service IDs by name
     *
     * @return list<string> the service IDs, which the handler locator must know
     */
    public static function configure(ContainerBuilder $container, array $workflows, array $activities): array
    {
        $registry = $container->getDefinition(Registry::class);
        foreach ($workflows as $name => $handler) {
            $registry->addMethodCall('workflow', [$name, $handler]);
        }
        foreach ($activities as $name => $handler) {
            $registry->addMethodCall('activity', [$name, $handler]);
        }
        $handlers = [...array_values($workflows), ...array_values($activities)];
        // Only an app that has workflows gets the route a dispatching worker calls
        if ($handlers !== []) {
            $container->getDefinition(AppCallbacks::class)->addMethodCall('workflows', [new Reference(Registry::class)]);
        }

        return $handlers;
    }
}
