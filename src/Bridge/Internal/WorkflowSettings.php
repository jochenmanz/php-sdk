<?php

declare(strict_types=1);

namespace Dapr\Bridge\Internal;

use InvalidArgumentException;

/**
 * Checks the `workflows` and `activities` of {@see CallbackSettings}.
 *
 * @internal
 */
final class WorkflowSettings
{
    private function __construct() {}

    /**
     * @return array<array-key, non-empty-array<array-key, string>> handler class names by name and version
     */
    public static function workflows(mixed $workflows): array
    {
        $named = [];
        // @mago-expect analysis:mixed-assignment — settings of the app; every value is checked below
        foreach (self::isMap($workflows) ? $workflows : [null] as $name => $handler) {
            // @mago-expect analysis:mixed-assignment — checked in the next line
            $versions = is_string($handler) ? ['' => $handler] : $handler;
            if (!is_array($versions) || $versions === []) {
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
     * @return array<array-key, string> handler class names by name
     */
    public static function activities(mixed $handlers): array
    {
        $isHandler = static fn(mixed $handler): bool => is_string($handler) && $handler !== '';
        if (!self::isMap($handlers) || !array_all($handlers, $isHandler)) {
            throw new InvalidArgumentException('dapr.activities must map names to handler class names');
        }

        /** @var array<array-key, string> $handlers */
        return $handlers;
    }

    /**
     * Whether the entries have names. PHP turns a name such as `123` into an integer key, so only a list has none.
     *
     * @psalm-assert-if-true array<array-key, mixed> $entries
     */
    private static function isMap(mixed $entries): bool
    {
        return is_array($entries) && ($entries === [] || !array_is_list($entries));
    }
}
