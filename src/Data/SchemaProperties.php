<?php

declare(strict_types=1);

namespace Wicket\Directory\Data;

/**
 * Finds a JSON schema's field definitions, wherever the schema puts them.
 *
 * A field is usually in the schema's top-level `properties`. A conditional
 * field is only in a branch: `dependencies`, `oneOf`, `anyOf`, `allOf`, or
 * `if` / `then` / `else`, at any depth of branches (staging's
 * `license_details.licensingBody` is in `dependencies → haveLicense → oneOf`).
 * Only branches of the schema itself count, not those inside a property.
 *
 * A top-level definition wins: `haveLicense` stays a boolean although its
 * branches redefine it as `enum: [false]` / `[true]`. A field defined only in
 * branches gets the union of their enums, in order of first appearance.
 *
 * A repeater is an array of objects; its subfields are its items'
 * properties. Admin\SchemaFields (the facet picker) and EnumLabels (facet
 * labels) read schemas through this class, so they agree on what a field is.
 */
final class SchemaProperties
{
    /**
     * Keywords whose value is a list of branches.
     */
    private const LIST_KEYWORDS = ['oneOf', 'anyOf', 'allOf'];

    /**
     * Keywords whose value is one branch.
     */
    private const SINGLE_KEYWORDS = ['if', 'then', 'else'];

    /**
     * How deep branches are followed, so a malformed schema can't loop.
     */
    private const MAX_DEPTH = 8;

    /**
     * Every field of a schema: the top-level ones in order, then those only branches define.
     *
     * @param array<string, mixed> $schema The JSON schema (`attributes.schema`).
     *
     * @return array<string, array<string, mixed>> Field name => property definition.
     */
    public static function all(array $schema): array
    {
        $fields = [];

        foreach (self::properties($schema) as $field => $property) {
            $fields[(string) $field] = $property;
        }

        foreach (self::branch_properties($schema) as $field => $definitions) {
            $fields[$field] ??= self::merge($definitions);
        }

        return $fields;
    }

    /**
     * One field's definition.
     *
     * @param array<string, mixed> $schema The JSON schema (`attributes.schema`).
     * @param string               $field  Field name.
     * @param string               $sub    A repeater subfield, or ''.
     *
     * @return array<string, mixed>|null Null when the schema doesn't define it.
     */
    public static function find(array $schema, string $field, string $sub = ''): ?array
    {
        $property = self::properties($schema)[$field] ?? null;

        if ($property === null) {
            $definitions = self::branch_properties($schema)[$field] ?? [];
            $property = $definitions === [] ? null : self::merge($definitions);
        }

        if ($property === null || $sub === '') {
            return $property;
        }

        return self::subfields($property)[$sub] ?? null;
    }

    /**
     * A repeater's subfields.
     *
     * @param array<string, mixed> $property A property definition.
     *
     * @return array<string, array<string, mixed>> Subfield name => definition; empty when the
     *                                             property isn't an array of objects.
     */
    public static function subfields(array $property): array
    {
        $items = is_array($property['items'] ?? null) ? $property['items'] : null;

        if (self::type($property) !== 'array' || $items === null || !in_array(self::type($items), ['object', null], true)) {
            return [];
        }

        return self::properties($items);
    }

    /**
     * A property's JSON type. A type list like `["string", "null"]` gives its first non-null type.
     *
     * @param array<string, mixed> $property JSON schema property.
     *
     * @return string|null
     */
    public static function type(array $property): ?string
    {
        $type = $property['type'] ?? null;

        if (is_array($type)) {
            $type = array_values(array_filter($type, static fn (mixed $item): bool => is_string($item) && $item !== 'null'))[0] ?? null;
        }

        return is_string($type) ? $type : null;
    }

    /**
     * A property's enum: its own, else its items' (a multi-value field).
     *
     * @param array<string, mixed> $property JSON schema property.
     *
     * @return array{values: list<mixed>, names: list<mixed>}|null Null when it has none. `names`
     *                                                             are the `enumNames`, aligned with
     *                                                             the values (null where missing).
     */
    public static function enum(array $property): ?array
    {
        $holder = is_array($property['enum'] ?? null)
            ? $property
            : (is_array($property['items']['enum'] ?? null) ? $property['items'] : null);

        if ($holder === null) {
            return null;
        }

        $values = array_values($holder['enum']);
        $names = is_array($holder['enumNames'] ?? null) ? array_values($holder['enumNames']) : [];

        return [
            'values' => $values,
            'names'  => array_map(static fn (int $index): mixed => $names[$index] ?? null, array_keys($values)),
        ];
    }

    /**
     * A schema's own `properties`, those that are objects.
     *
     * @param array<string, mixed> $schema A JSON schema or branch.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function properties(array $schema): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

        return array_filter($properties, 'is_array');
    }

    /**
     * The definitions of each field in the schema's branches, in document order.
     *
     * @param array<string, mixed> $schema The JSON schema.
     *
     * @return array<string, list<array<string, mixed>>> Field name => its definitions.
     */
    private static function branch_properties(array $schema): array
    {
        $found = [];

        foreach (self::branches($schema, 0) as $branch) {
            foreach (self::properties($branch) as $field => $property) {
                $found[(string) $field][] = $property;
            }
        }

        return $found;
    }

    /**
     * The branches under a schema or branch, depth first.
     *
     * A `dependencies` entry is a branch when it's a schema; a list of field
     * names (a property dependency) isn't.
     *
     * @param array<string, mixed> $schema A JSON schema or branch.
     * @param int                  $depth  Current depth.
     *
     * @return list<array<string, mixed>>
     */
    private static function branches(array $schema, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [];
        }

        $children = [];

        foreach (is_array($schema['dependencies'] ?? null) ? $schema['dependencies'] : [] as $dependency) {
            if (is_array($dependency) && !array_is_list($dependency)) {
                $children[] = $dependency;
            }
        }

        foreach (self::LIST_KEYWORDS as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (is_array($branch)) {
                    $children[] = $branch;
                }
            }
        }

        foreach (self::SINGLE_KEYWORDS as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                $children[] = $schema[$keyword];
            }
        }

        $all = [];

        foreach ($children as $child) {
            $all[] = $child;
            array_push($all, ...self::branches($child, $depth + 1));
        }

        return $all;
    }

    /**
     * One definition from a field's branch definitions: the first, with the
     * union of their enums (on the property, or on its items).
     *
     * @param non-empty-list<array<string, mixed>> $definitions The field's definitions.
     *
     * @return array<string, mixed>
     */
    private static function merge(array $definitions): array
    {
        $merged = $definitions[0];

        foreach ($definitions as $definition) {
            if (!isset($merged['type']) && isset($definition['type'])) {
                $merged['type'] = $definition['type'];
            }

            if (!isset($merged['items']) && is_array($definition['items'] ?? null)) {
                $merged['items'] = $definition['items'];
            }
        }

        $on_items = !is_array($merged['enum'] ?? null) && is_array($merged['items'] ?? null);
        $values = [];
        $names = [];

        foreach ($definitions as $definition) {
            $enum = self::enum($definition);

            foreach ($enum['values'] ?? [] as $index => $value) {
                $key = json_encode($value);

                if (!array_key_exists($key, $values)) {
                    $values[$key] = $value;
                    $names[$key] = $enum['names'][$index];
                }
            }
        }

        if ($values === []) {
            return $merged;
        }

        $holder = $on_items ? $merged['items'] : $merged;
        $holder['enum'] = array_values($values);
        $holder['enumNames'] = array_values($names);

        if ($on_items) {
            $merged['items'] = $holder;
        } else {
            $merged = $holder;
        }

        return $merged;
    }
}
