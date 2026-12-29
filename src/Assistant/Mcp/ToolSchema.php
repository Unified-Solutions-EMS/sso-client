<?php

namespace Unified\SsoClient\Assistant\Mcp;

use stdClass;

/**
 * A tool's `parameters` as a valid JSON Schema object. PHP writes an empty
 * array as `[]`, but the standard needs `{}` where a schema or a map of
 * schemas is meant (a tool with no arguments), and clients refuse the whole
 * list over one bad schema. `required`, `enum`, `default` and the like are
 * left as they are.
 */
final class ToolSchema
{
    /** Keywords holding a map of name => schema. */
    private const MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /** Keywords holding one schema (or, for older dialects' `items`, a list). */
    private const SCHEMAS = ['items', 'additionalProperties', 'unevaluatedProperties', 'propertyNames', 'contains', 'not', 'if', 'then', 'else'];

    /** Keywords holding a list of schemas. */
    private const LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public static function from(array $parameters): array
    {
        return ['type' => 'object', ...self::keywords($parameters)];
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private static function keywords(array $schema): array
    {
        foreach ($schema as $keyword => $value) {
            if (! is_array($value)) {
                continue;
            }

            if (in_array($keyword, self::MAPS, true)) {
                $schema[$keyword] = $value === [] ? new stdClass : array_map(self::schema(...), $value);
            } elseif (in_array($keyword, self::LISTS, true) || ($keyword === 'items' && $value !== [] && array_is_list($value))) {
                $schema[$keyword] = array_map(self::schema(...), $value);
            } elseif (in_array($keyword, self::SCHEMAS, true)) {
                $schema[$keyword] = self::schema($value);
            }
        }

        return $schema;
    }

    private static function schema(mixed $schema): mixed
    {
        if (! is_array($schema)) {
            return $schema;
        }

        return $schema === [] ? new stdClass : self::keywords($schema);
    }
}
