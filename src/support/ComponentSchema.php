<?php

namespace MM\Meros\Support;

use MM\Meros\Contracts\Features\Components\Field;
use MM\Meros\Contracts\Features\Components\FieldGroup;
use MM\Meros\Contracts\Features\Components\FieldRow;
use MM\Meros\Contracts\Features\Components\Form;
use MM\Meros\Contracts\Features\Serializable;
use ReflectionNamedType;
use ReflectionObject;
use ReflectionType;
use ReflectionUnionType;

final class ComponentSchema {
    /**
     * Generates the schema of properties emitted by storage serialization.
     *
     * @param Serializable $component The component definition.
     * @param array $properties Its persistable property names and values.
     * @return array
     */
    public static function generate(Serializable $component, array $properties): array {
        $reflection = new ReflectionObject($component);
        $schema = ['type' => 'object', 'properties' => [], 'additionalProperties' => false];

        foreach (array_keys($properties) as $name) {
            $type = null;

            foreach (['get', 'is', 'has'] as $prefix) {
                if ($reflection->hasMethod($prefix . ucfirst($name))) {
                    $type = $reflection->getMethod($prefix . ucfirst($name))->getReturnType();
                    break;
                }
            }

            if ($type === null && $reflection->hasProperty($name)) {
                $type = $reflection->getProperty($name)->getType();
            }

            $schema['properties'][$name] = self::phpType($type);
        }

        if ($component instanceof Form || $component instanceof FieldGroup) {
            $schema['properties']['rows'] = ['type' => 'array', 'items' => ['$ref' => '#/$defs/row']];
            $schema['required'] = ['rows'];
        }

        if ($component instanceof FieldRow) {
            $schema['properties']['fields'] = ['type' => 'array', 'items' => ['$ref' => '#/$defs/field']];
            $schema['properties']['childGroup'] = ['anyOf' => [['type' => 'null'], ['$ref' => '#/$defs/group']]];
            $schema['anyOf'] = [['required' => ['fields']], ['required' => ['childGroup']]];
        }

        if ($component instanceof Field) {
            $schema['properties']['type'] = ['const' => $component->getType()];
            $schema['properties']['name'] = ['type' => 'string', 'minLength' => 1];
            $schema['required'] = ['type', 'name'];

            if (array_key_exists('fields', $properties)) {
                $schema['properties']['fields'] = ['type' => 'array', 'items' => ['$ref' => '#/$defs/field']];
            }
        }

        return $schema;
    }

    /**
     * Converts native declared types, preserving nullable and union types.
     *
     * @param ReflectionType|null $type The declared property/getter type.
     * @return array
     */
    private static function phpType(?ReflectionType $type): array {
        if ($type === null) {
            return ['type' => ['null', 'boolean', 'integer', 'number', 'string', 'array', 'object']];
        }

        if ($type instanceof ReflectionUnionType) {
            return ['anyOf' => array_map(fn (ReflectionType $member): array => self::phpType($member), $type->getTypes())];
        }

        if (!($type instanceof ReflectionNamedType) || $type->getName() === 'mixed') {
            return ['type' => ['null', 'boolean', 'integer', 'number', 'string', 'array', 'object']];
        }

        $types = match ($type->getName()) {
            'int' => ['integer'],
            'float' => ['number'],
            'bool', 'true', 'false' => ['boolean'],
            'string' => ['string'],
            // PHP arrays serialize as either JSON arrays or JSON objects.
            'array' => ['array', 'object'],
            'null' => ['null'],
            default => ['object'],
        };

        if ($type->allowsNull() && !in_array('null', $types, true)) {
            $types[] = 'null';
        }

        return ['type' => count($types) === 1 ? $types[0] : $types];
    }
}
