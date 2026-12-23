<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal;

use InvalidArgumentException;

/**
 * Reads the `workflows` and `activities` of `config/dapr.php`.
 *
 * @internal
 */
final class WorkflowSettings
{
    private function __construct() {}

    /**
     * @return array<string, non-empty-array<array-key, string>> handler class names by name and version
     */
    public static function workflows(mixed $workflows): array
    {
        $named = [];
        // @mago-expect analysis:mixed-assignment — settings of the app; every value is checked below
        foreach (is_array($workflows) ? $workflows : [null] as $name => $handler) {
            // @mago-expect analysis:mixed-assignment — checked in the next line
            $versions = is_string($handler) ? ['' => $handler] : $handler;
            if (!is_string($name) || !is_array($versions) || $versions === []) {
                throw self::invalidWorkflows();
            }
            // @mago-expect analysis:mixed-assignment — checked in the next line
            foreach ($versions as $version => $class) {
                $named[$name][$version] = is_string($class) && $class !== '' ? $class : throw self::invalidWorkflows();
            }
        }

        return $named;
    }

    private static function invalidWorkflows(): InvalidArgumentException
    {
        return new InvalidArgumentException(
            'dapr.workflows must map names to handler class names, or to one handler class name per version',
        );
    }

    /**
     * @return array<string, string> handler class names by name
     */
    public static function activities(mixed $handlers): array
    {
        $isNamed = static fn(mixed $handler, int|string $name): bool => (
            is_string($name)
            && is_string($handler)
            && $handler !== ''
        );
        if (!is_array($handlers) || !array_all($handlers, $isNamed)) {
            throw new InvalidArgumentException('dapr.activities must map names to handler class names');
        }

        /** @var array<string, string> $handlers */
        return $handlers;
    }
}
