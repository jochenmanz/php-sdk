<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

/**
 * Repairs JSON schemas written as PHP arrays or decoded into them, where `{}` and `[]` are the same empty array. Language
 * models refuse a schema with a list in the place of an object.
 *
 * @internal
 */
final class JsonSchema
{
    /** Keywords whose value maps names to schemas, or to lists of names as well in the case of `dependencies`. */
    private const array MAPS = [
        'properties',
        'patternProperties',
        '$defs',
        'definitions',
        'dependentSchemas',
        'dependencies',
    ];

    /** Keywords whose value is a schema or a list of schemas; the value of all others is left alone. */
    private const array SCHEMAS = [
        'items',
        'prefixItems',
        'additionalItems',
        'additionalProperties',
        'unevaluatedItems',
        'unevaluatedProperties',
        'contains',
        'propertyNames',
        'allOf',
        'anyOf',
        'oneOf',
        'not',
        'if',
        'then',
        'else',
    ];

    private function __construct() {}

    /**
     * @return mixed the schema, with an object for each empty array that has to be one
     */
    public static function withObjects(mixed $schema): mixed
    {
        if (!is_array($schema)) {
            return $schema;
        }
        // @mago-expect analysis:mixed-assignment — a schema holds any JSON
        foreach ($schema as $keyword => $value) {
            if (!is_array($value)) {
                continue;
            }
            if ($keyword === 'dependentRequired') {
                $schema[$keyword] = (object) $value; // maps names to lists of names
            } elseif (in_array($keyword, self::MAPS, true)) {
                $schema[$keyword] = (object) array_map(self::withObjects(...), $value);
            } elseif (in_array($keyword, self::SCHEMAS, true)) {
                $isList = $value !== [] && array_is_list($value);
                $schema[$keyword] = $isList ? array_map(self::withObjects(...), $value) : self::withObjects($value);
            }
        }

        return $schema === [] ? (object) [] : $schema;
    }

    /**
     * @param list<array<string, mixed>>|null $tools
     *
     * @return list<array<string, mixed>>|null
     */
    public static function ofTools(?array $tools): ?array
    {
        return $tools === null ? null : array_map(static function (array $tool): array {
                $function = $tool['function'] ?? null;
                if (is_array($function) && array_key_exists('parameters', $function)) {
                    $tool['function'] = [...$function, 'parameters' => self::withObjects($function['parameters'])];
                }

                return $tool;
            }, $tools);
    }
}
