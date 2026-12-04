<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use Opis\JsonSchema\Validator;
use stdClass;

final class ToolSchemaValidator
{
    private const array BOUNDARY_KEYS = [
        'tenantid', 'accountid', 'companyid', 'actorid', 'activeroleid', 'scope', 'grants', 'hostscopehash',
    ];

    public function lint(stdClass $schema): void
    {
        $this->assertSafeTree($schema);
        if (($schema->type ?? null) !== 'object') {
            throw new McpFailure('invalid_tool_schema');
        }
        $this->lintNode($schema, $schema);
    }

    public function assertSafeTree(mixed $value, int $depth = 0): void
    {
        if ($depth > 48) {
            throw new McpFailure('structure_too_deep');
        }
        if (is_float($value)) {
            throw new McpFailure('non_integer_number', 422);
        }
        if (!is_array($value) && !$value instanceof stdClass) {
            return;
        }
        foreach ($value as $key => $child) {
            if (is_string($key)) {
                $this->assertBoundaryFree($key);
            }
            $this->assertSafeTree($child, $depth + 1);
        }
    }

    public function validate(stdClass $arguments, stdClass $schema): void
    {
        $this->assertSafeTree($arguments);
        if (class_exists(Validator::class)) {
            if (!(new Validator())->validate($arguments, $schema)->isValid()) {
                throw new McpFailure('invalid_tool_arguments');
            }

            return;
        }
        if (!$this->matchesSchema($arguments, $schema, $schema)) {
            throw new McpFailure('invalid_tool_arguments');
        }
    }

    private function matchesSchema(mixed $value, stdClass|bool $node, stdClass $root): bool
    {
        if (is_bool($node)) {
            return $node;
        }
        if (isset($node->{'$ref'}) && is_string($node->{'$ref'})
            && preg_match('/\A#\/\\$defs\/([a-zA-Z0-9_]+)\z/', $node->{'$ref'}, $match) === 1
            && isset($root->{'$defs'}->{$match[1]})) {
            return $this->matchesSchema($value, $root->{'$defs'}->{$match[1]}, $root);
        }
        if (property_exists($node, 'const') && $value !== $node->const) {
            return false;
        }
        if (isset($node->enum) && is_array($node->enum) && !in_array($value, $node->enum, true)) {
            return false;
        }
        if (isset($node->type) && !$this->matchesType($value, $node->type)) {
            return false;
        }
        if (isset($node->allOf) && is_array($node->allOf)) {
            foreach ($node->allOf as $sub) {
                if (!$this->matchesSchema($value, $sub, $root)) {
                    return false;
                }
            }
        }
        if (isset($node->anyOf) && is_array($node->anyOf)) {
            $ok = false;
            foreach ($node->anyOf as $sub) {
                if ($this->matchesSchema($value, $sub, $root)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return false;
            }
        }
        if (isset($node->oneOf) && is_array($node->oneOf)) {
            $matches = 0;
            foreach ($node->oneOf as $sub) {
                if ($this->matchesSchema($value, $sub, $root)) {
                    ++$matches;
                }
            }
            if ($matches !== 1) {
                return false;
            }
        }
        if (property_exists($node, 'not') && $this->matchesSchema($value, $node->not, $root)) {
            return false;
        }
        if (is_string($value)) {
            $len = mb_strlen($value, 'UTF-8');
            if ((isset($node->minLength) && $len < $node->minLength) || (isset($node->maxLength) && $len > $node->maxLength)) {
                return false;
            }
            if (isset($node->pattern) && is_string($node->pattern) && preg_match('~'.str_replace('~', '\~', $node->pattern).'~u', $value) !== 1) {
                return false;
            }
        } elseif (is_int($value)) {
            if ((isset($node->minimum) && $value < $node->minimum) || (isset($node->maximum) && $value > $node->maximum)) {
                return false;
            }
        } elseif (is_array($value)) {
            if ((isset($node->minItems) && count($value) < $node->minItems) || (isset($node->maxItems) && count($value) > $node->maxItems)) {
                return false;
            }
            if (property_exists($node, 'items')) {
                foreach ($value as $item) {
                    if (!$this->matchesSchema($item, $node->items, $root)) {
                        return false;
                    }
                }
            }
        } elseif ($value instanceof stdClass) {
            $vars = get_object_vars($value);
            if (isset($node->minProperties) && count($vars) < $node->minProperties) {
                return false;
            }
            foreach ($node->required ?? [] as $req) {
                if (!array_key_exists($req, $vars)) {
                    return false;
                }
            }
            if (isset($node->dependentRequired) && $node->dependentRequired instanceof stdClass) {
                foreach (get_object_vars($node->dependentRequired) as $prop => $deps) {
                    if (array_key_exists($prop, $vars)) {
                        foreach ($deps as $dep) {
                            if (!array_key_exists($dep, $vars)) {
                                return false;
                            }
                        }
                    }
                }
            }
            $props = isset($node->properties) && $node->properties instanceof stdClass ? get_object_vars($node->properties) : [];
            $additional = $node->additionalProperties ?? true;
            foreach ($vars as $k => $v) {
                if (array_key_exists($k, $props)) {
                    if (!$this->matchesSchema($v, $props[$k], $root)) {
                        return false;
                    }
                } elseif (!$this->matchesSchema($v, $additional, $root)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function matchesType(mixed $value, string|array $type): bool
    {
        foreach ((array) $type as $t) {
            $ok = match ($t) {
                'string' => is_string($value),
                'integer' => is_int($value),
                'boolean' => is_bool($value),
                'object' => $value instanceof stdClass,
                'array' => is_array($value) && array_is_list($value),
                'null' => $value === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    public function assertDescription(string $description): void
    {
        if (!mb_check_encoding($description, 'UTF-8') || mb_strlen($description, 'UTF-8') < 10
            || mb_strlen($description, 'UTF-8') > 512
            || preg_match('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{E0000}-\x{E007F}]/u', $description) !== 0) {
            throw new McpFailure('invalid_tool_description');
        }
    }

    private function assertBoundaryFree(string $key): void
    {
        if ($this->isBoundaryKey($key)) {
            throw new McpFailure('boundary_parameter_forbidden');
        }
    }

    private function isBoundaryKey(string $key): bool
    {
        return in_array(strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key)), self::BOUNDARY_KEYS, true);
    }

    public function projectBoundaryFree(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map($this->projectBoundaryFree(...), $value);
            }
            $value = (object) $value;
        }
        if (!$value instanceof stdClass) {
            return $value;
        }
        $projected = new stdClass();
        foreach (get_object_vars($value) as $key => $child) {
            if (!$this->isBoundaryKey((string) $key)) {
                $projected->{$key} = $this->projectBoundaryFree($child);
            }
        }

        return $projected;
    }

    private function lintNode(stdClass|bool $node, stdClass $root): void
    {
        if (is_bool($node)) {
            return;
        }
        $types = (array) ($node->type ?? []);
        if (in_array('number', $types, true)) {
            throw new McpFailure('non_integer_number', 422);
        }
        foreach ($types as $type) {
            if (!in_array($type, ['string', 'integer', 'boolean', 'object', 'array', 'null'], true)) {
                throw new McpFailure('invalid_tool_schema');
            }
        }
        if (property_exists($node, '$schema') && $node->{'$schema'} !== 'https://json-schema.org/draft/2020-12/schema') {
            throw new McpFailure('invalid_tool_schema_dialect');
        }
        if ((in_array('object', $types, true) || isset($node->properties) || isset($node->patternProperties))
            && ($node->additionalProperties ?? null) !== false) {
            throw new McpFailure('open_object_schema');
        }
        if (property_exists($node, 'description')) {
            if (!is_string($node->description)) {
                throw new McpFailure('invalid_tool_description');
            }
            $this->assertDescription($node->description);
        }
        foreach ($node->required ?? [] as $key) {
            if (!is_string($key)) {
                throw new McpFailure('invalid_tool_schema');
            }
            $this->assertBoundaryFree($key);
        }
        foreach (get_object_vars($node) as $keyword => $child) {
            if ($keyword === '$ref' && (!is_string($child)
                || preg_match('/\A#\/\\$defs\/([a-zA-Z0-9_]+)\z/', $child, $match) !== 1
                || !isset($root->{'$defs'}->{$match[1]}))) {
                throw new McpFailure('invalid_tool_schema_reference');
            }
            if (in_array($keyword, ['$dynamicRef', '$recursiveRef', '$id', '$anchor', '$dynamicAnchor'], true)) {
                throw new McpFailure('invalid_tool_schema_reference');
            }
            if (in_array($keyword, ['properties', '$defs', 'definitions', 'patternProperties', 'dependentSchemas',
                'allOf', 'oneOf', 'anyOf', 'prefixItems'], true)) {
                if (!is_array($child) && !$child instanceof stdClass) {
                    throw new McpFailure('invalid_tool_schema');
                }
                foreach ($child instanceof stdClass ? get_object_vars($child) : $child as $schema) {
                    $this->lintChild($schema, $root);
                }
            }
            if (in_array($keyword, ['items', 'contains', 'additionalProperties', 'unevaluatedProperties',
                'unevaluatedItems', 'propertyNames', 'not', 'if', 'then', 'else'], true)) {
                $this->lintChild($child, $root);
            }
        }
    }

    private function lintChild(mixed $child, stdClass $root): void
    {
        if (!$child instanceof stdClass && !is_bool($child)) {
            throw new McpFailure('invalid_tool_schema');
        }
        $this->lintNode($child, $root);
    }
}
