<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use stdClass;

/**
 * Build-time and runtime recursive JSON Schema Draft 2020-12 boundary & zero-float validator (W9 / S11).
 *
 * Traverses `properties`, `items`, `oneOf`, `anyOf`, `allOf`, `$defs`, `definitions`,
 * `patternProperties`, `dependentSchemas`, `additionalProperties`, and conditional subschemas.
 * Rejects any boundary/identity field name (including camelCase/mixed-case) and any `type: "number"`.
 */
final readonly class RecursiveBoundarySchemaValidator
{
    /** @var list<string> */
    private const array NORMALIZED_FORBIDDEN_BOUNDARY_KEYS = [
        'tenantid',
        'accountid',
        'companyid',
        'activecompanyid',
        'actorid',
        'actoruserid',
        'activeroleid',
        'scope',
        'grants',
        'hostscopehash',
        'policyepoch',
        'incarnation',
    ];

    /** @var list<string> */
    private const array MAP_KEYWORDS = [
        '$defs',
        'definitions',
        'patternProperties',
        'dependentSchemas',
    ];

    /** @var list<string> */
    private const array LIST_KEYWORDS = [
        'oneOf',
        'anyOf',
        'allOf',
        'prefixItems',
    ];

    /** @var list<string> */
    private const array SINGLE_KEYWORDS = [
        'not',
        'if',
        'then',
        'else',
        'contains',
        'propertyNames',
        'unevaluatedProperties',
        'unevaluatedItems',
    ];

    /**
     * @param array<string, mixed>|stdClass $descriptor
     */
    public function validateDescriptor(array|stdClass $descriptor): void
    {
        $map = $descriptor instanceof stdClass ? get_object_vars($descriptor) : $descriptor;

        $inputSchema = $map['input_schema'] ?? null;
        if (! is_array($inputSchema) && ! $inputSchema instanceof stdClass) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_tool_schema',
                detail: 'MCP tool descriptor requires an object input_schema.',
                httpStatusOverride: 422,
            );
        }
        $this->validate($inputSchema, isInput: true, pointer: '#/input_schema');

        if (array_key_exists('output_schema', $map) && $map['output_schema'] !== null) {
            $outputSchema = $map['output_schema'];
            if (! is_array($outputSchema) && ! $outputSchema instanceof stdClass) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.invalid_tool_schema',
                    detail: 'MCP tool descriptor output_schema must be a JSON Schema object.',
                    httpStatusOverride: 422,
                );
            }
            $this->validate($outputSchema, isInput: false, pointer: '#/output_schema');
        }
    }

    /**
     * @param array<string, mixed>|stdClass $schema
     */
    public function validate(
        array|stdClass $schema,
        bool $isInput = true,
        string $pointer = '#',
        int $depth = 0,
    ): void {
        if ($depth > 48) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.schema_depth_exceeded',
                detail: sprintf('JSON Schema nesting depth exceeded at "%s".', $pointer),
                context: ['pointer' => $pointer],
                httpStatusOverride: 422,
            );
        }

        $node = $schema instanceof stdClass ? get_object_vars($schema) : $schema;

        if ($this->declaresNumberType($node)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.float_schema_forbidden',
                detail: sprintf(
                    'W9/S11 Violation at "%s": JSON Schema type "number" (float) is strictly forbidden; use integer minor units or string decimal.',
                    $pointer,
                ),
                context: ['pointer' => $pointer],
                httpStatusOverride: 422,
            );
        }

        if ($isInput && $this->isObjectSchemaNode($node)) {
            if (! array_key_exists('additionalProperties', $node) || $node['additionalProperties'] !== false) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.open_object_schema_forbidden',
                    detail: sprintf(
                        'W9/S11 Violation at "%s": input object schema must declare "additionalProperties: false".',
                        $pointer,
                    ),
                    context: ['pointer' => $pointer],
                    httpStatusOverride: 422,
                );
            }
        }

        if (array_key_exists('required', $node)) {
            $required = $node['required'];
            if (! is_array($required) || ! array_is_list($required)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.invalid_tool_schema',
                    detail: sprintf('Invalid "required" keyword at "%s".', $pointer),
                    context: ['pointer' => $pointer],
                    httpStatusOverride: 422,
                );
            }
            foreach ($required as $reqField) {
                if (! is_string($reqField)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'mcp.invalid_tool_schema',
                        detail: sprintf('Non-string entry in "required" at "%s".', $pointer),
                        context: ['pointer' => $pointer],
                        httpStatusOverride: 422,
                    );
                }
                if ($isInput && self::isForbiddenBoundaryField($reqField)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'mcp.boundary_schema_forbidden',
                        detail: sprintf(
                            'W9/S11 Violation at "%s/required": boundary field "%s" is strictly forbidden.',
                            $pointer,
                            $reqField,
                        ),
                        context: ['pointer' => $pointer.'/required', 'field' => $reqField],
                        httpStatusOverride: 422,
                    );
                }
            }
        }

        if (array_key_exists('properties', $node)) {
            $properties = $node['properties'];
            if ($properties instanceof stdClass) {
                $properties = get_object_vars($properties);
            }
            if (! is_array($properties)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.invalid_tool_schema',
                    detail: sprintf('Keyword "properties" at "%s" must be an object map.', $pointer),
                    context: ['pointer' => $pointer],
                    httpStatusOverride: 422,
                );
            }

            foreach ($properties as $propKey => $propSchema) {
                $propName = (string) $propKey;
                $propPointer = self::appendPointer($pointer, ['properties', $propName]);
                if ($isInput && self::isForbiddenBoundaryField($propName)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'mcp.boundary_schema_forbidden',
                        detail: sprintf(
                            'W9/S11 Violation at "%s": forbidden boundary field "%s" must not appear in MCP input schema.',
                            $propPointer,
                            $propName,
                        ),
                        context: ['pointer' => $propPointer, 'field' => $propName],
                        httpStatusOverride: 422,
                    );
                }
                $this->validateSubschema($propSchema, $isInput, $propPointer, $depth + 1);
            }
        }

        if (array_key_exists('items', $node)) {
            $items = $node['items'];
            if (is_array($items) && $items !== [] && array_is_list($items)) {
                foreach ($items as $idx => $itemSchema) {
                    $this->validateSubschema(
                        $itemSchema,
                        $isInput,
                        self::appendPointer($pointer, ['items', (string) $idx]),
                        $depth + 1,
                    );
                }
            } else {
                $this->validateSubschema(
                    $items,
                    $isInput,
                    self::appendPointer($pointer, ['items']),
                    $depth + 1,
                );
            }
        }

        foreach (self::MAP_KEYWORDS as $keyword) {
            if (! array_key_exists($keyword, $node)) {
                continue;
            }
            $map = $node[$keyword];
            if ($map instanceof stdClass) {
                $map = get_object_vars($map);
            }
            if (! is_array($map)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.invalid_tool_schema',
                    detail: sprintf('Keyword "%s" at "%s" must be a schema map.', $keyword, $pointer),
                    context: ['pointer' => $pointer],
                    httpStatusOverride: 422,
                );
            }
            foreach ($map as $entryKey => $subSchema) {
                $entryName = (string) $entryKey;
                $subPointer = self::appendPointer($pointer, [$keyword, $entryName]);
                if ($keyword === 'patternProperties' && $isInput && self::isForbiddenBoundaryField($entryName)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'mcp.boundary_schema_forbidden',
                        detail: sprintf('W9/S11 Violation at "%s": forbidden boundary pattern "%s".', $subPointer, $entryName),
                        context: ['pointer' => $subPointer, 'field' => $entryName],
                        httpStatusOverride: 422,
                    );
                }
                $this->validateSubschema($subSchema, $isInput, $subPointer, $depth + 1);
            }
        }

        foreach (self::LIST_KEYWORDS as $keyword) {
            if (! array_key_exists($keyword, $node)) {
                continue;
            }
            $list = $node[$keyword];
            if (! is_array($list) || ! array_is_list($list)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.invalid_tool_schema',
                    detail: sprintf('Keyword "%s" at "%s" must be a list of subschemas.', $keyword, $pointer),
                    context: ['pointer' => $pointer],
                    httpStatusOverride: 422,
                );
            }
            foreach ($list as $idx => $subSchema) {
                $this->validateSubschema(
                    $subSchema,
                    $isInput,
                    self::appendPointer($pointer, [$keyword, (string) $idx]),
                    $depth + 1,
                );
            }
        }

        if (array_key_exists('additionalProperties', $node) && (is_array($node['additionalProperties']) || $node['additionalProperties'] instanceof stdClass)) {
            $this->validateSubschema(
                $node['additionalProperties'],
                $isInput,
                self::appendPointer($pointer, ['additionalProperties']),
                $depth + 1,
            );
        }

        foreach (self::SINGLE_KEYWORDS as $keyword) {
            if (! array_key_exists($keyword, $node)) {
                continue;
            }
            $this->validateSubschema(
                $node[$keyword],
                $isInput,
                self::appendPointer($pointer, [$keyword]),
                $depth + 1,
            );
        }
    }

    #[\NoDiscard]
    public static function isForbiddenBoundaryField(string $fieldName): bool
    {
        $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $fieldName));

        return in_array($normalized, self::NORMALIZED_FORBIDDEN_BOUNDARY_KEYS, true);
    }

    private function validateSubschema(mixed $subSchema, bool $isInput, string $pointer, int $depth): void
    {
        if ($subSchema instanceof stdClass || is_array($subSchema)) {
            /** @var array<string, mixed>|stdClass $typed */
            $typed = $subSchema;
            $this->validate($typed, $isInput, $pointer, $depth);

            return;
        }

        if ($subSchema === false) {
            return;
        }

        if ($subSchema === true && $isInput) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.open_object_schema_forbidden',
                detail: sprintf('W9/S11 Violation at "%s": unconstrained boolean true schema is forbidden on input.', $pointer),
                context: ['pointer' => $pointer],
                httpStatusOverride: 422,
            );
        }

        if (! is_bool($subSchema)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_tool_schema',
                detail: sprintf('Invalid subschema node at "%s".', $pointer),
                context: ['pointer' => $pointer],
                httpStatusOverride: 422,
            );
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function declaresNumberType(array $node): bool
    {
        $type = $node['type'] ?? null;
        if ($type === 'number') {
            return true;
        }

        return is_array($type) && in_array('number', $type, true);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function isObjectSchemaNode(array $node): bool
    {
        $type = $node['type'] ?? null;
        if ($type === 'object') {
            return true;
        }
        if (is_array($type) && in_array('object', $type, true)) {
            return true;
        }

        return array_key_exists('properties', $node)
            || array_key_exists('patternProperties', $node)
            || array_key_exists('required', $node);
    }

    /**
     * @param list<string> $segments
     */
    private static function appendPointer(string $base, array $segments): string
    {
        $escaped = array_map(
            static fn (string $segment): string => str_replace(['~', '/'], ['~0', '~1'], $segment),
            $segments,
        );

        return rtrim($base, '/').'/'.implode('/', $escaped);
    }
}
