<?php

namespace CoderStudios\DoInterview\Reasoning;

use InvalidArgumentException;

/**
 * Checks a JSON schema against the limits that structured output puts on one, before any request
 * is made. A provider's own error for a bad schema is not kept (see ReasoningException), so the
 * mistake is named here instead, with where it is.
 *
 * The limits are the ones Claude's structured outputs document (December 2026): every object
 * closes itself with additionalProperties false, and numeric and string length limits are not
 * supported. A schema that passes here suits the stricter driver, so it suits them all.
 */
final class SchemaCheck
{
    private const UNSUPPORTED = ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength'];

    /**
     * @param  array<string, mixed>  $schema
     */
    public static function assertUsable(array $schema): void
    {
        if (($schema['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException('The schema must describe an object at its top level.');
        }

        self::walk($schema, '$');
    }

    /**
     * @param  array<array-key, mixed>  $node
     */
    private static function walk(array $node, string $path): void
    {
        foreach (self::UNSUPPORTED as $keyword) {
            if (array_key_exists($keyword, $node)) {
                throw new InvalidArgumentException("The schema uses \"{$keyword}\" at {$path}, which structured output does not support. Say the limit in the description instead and check it in code.");
            }
        }

        $type = $node['type'] ?? null;
        if ($type === 'object' || (is_array($type) && in_array('object', $type, true)) || isset($node['properties'])) {
            if (($node['additionalProperties'] ?? null) !== false) {
                throw new InvalidArgumentException("The object at {$path} needs \"additionalProperties\": false.");
            }
        }

        foreach (['properties', '$defs', 'definitions'] as $map) {
            if (is_array($node[$map] ?? null)) {
                foreach ($node[$map] as $name => $child) {
                    if (is_array($child)) {
                        self::walk($child, "{$path}.{$name}");
                    }
                }
            }
        }

        if (is_array($node['items'] ?? null)) {
            self::walk($node['items'], "{$path}[]");
        }

        foreach (['anyOf', 'allOf'] as $list) {
            if (is_array($node[$list] ?? null)) {
                foreach ($node[$list] as $i => $child) {
                    if (is_array($child)) {
                        self::walk($child, "{$path}.{$list}[{$i}]");
                    }
                }
            }
        }
    }
}
