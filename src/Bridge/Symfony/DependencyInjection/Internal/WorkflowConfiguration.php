<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection\Internal;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * The `workflows` and `activities` settings of the bundle.
 *
 * @internal
 */
final class WorkflowConfiguration
{
    private function __construct() {}

    public static function workflows(): ArrayNodeDefinition
    {
        $workflows = new ArrayNodeDefinition('workflows');
        $workflows->info(
            'Workflows by name: the service ID of an invokable class, or one per version, with the current version last',
        );
        // Preserve hyphens in names, as in activities().
        $workflows->normalizeKeys(false);
        $versions = $workflows->useAttributeAsKey('name')->arrayPrototype();
        $versions->normalizeKeys(false)->requiresAtLeastOneElement();
        $versions
            ->beforeNormalization()
            ->ifString()
            ->then(static fn(string $handler): array => ['' => $handler]);
        $versions->useAttributeAsKey('version')->scalarPrototype()->cannotBeEmpty();

        return $workflows;
    }

    public static function activities(): ArrayNodeDefinition
    {
        $activities = new ArrayNodeDefinition('activities');
        $activities->info('Workflow activities by name: service IDs of invokable classes');
        // Preserve hyphens in handler names (e.g. `Send-Mail` must not become `Send_Mail`).
        $activities->normalizeKeys(false);
        $activities->useAttributeAsKey('name')->scalarPrototype()->cannotBeEmpty();

        return $activities;
    }
}
