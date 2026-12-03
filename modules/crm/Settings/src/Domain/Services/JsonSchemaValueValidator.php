<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Settings\SettingDefinition;
use stdClass;

/**
 * Pure JSON Schema Draft 2020-12 validator for setting values (`ADR-N13`).
 * Zero framework/vendor I/O dependencies; emits `settings.schema_validation_failed` with RFC 6901 `FieldViolation` items.
 */
final readonly class JsonSchemaValueValidator
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private const string ISO_DATE_PATTERN = '/\A\d{4}-\d{2}-\d{2}\z/';

    private const string ISO_DATETIME_PATTERN = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+\-]\d{2}:\d{2})\z/i';

    /**
     * Validates `$value` against `$definition->jsonSchema202012`.
     *
     * @throws DomainProblem (`settings.schema_validation_failed`) when any keyword constraint fails
     */
    public function validate(SettingDefinition $definition, mixed $value): void
    {
        $schema = $definition->jsonSchema202012;
        $defs = $this->extractDefs($schema);
        /** @var list<FieldViolation> $violations */
        $violations = [];

        $this->validateNode($value, $schema, $defs, '', $violations);

        if ($violations !== []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.schema_validation_failed',
                detail: sprintf('Value for setting "%s" failed JSON Schema Draft 2020-12 validation.', $definition->key),
                context: ['setting_key' => $definition->key],
                violations: $violations,
            );
        }
    }

    /**
     * @param array<string, mixed> $rootSchema
     * @return array<string, array<string, mixed>>
     */
    private function extractDefs(array $rootSchema): array
    {
        $out = [];
        foreach (['$defs', 'definitions'] as $defsKey) {
            $raw = $rootSchema[$defsKey] ?? null;
            if (! is_array($raw)) {
                continue;
            }
            foreach ($raw as $name => $sub) {
                if (is_string($name) && is_array($sub)) {
                    /** @var array<string, mixed> $typedSub */
                    $typedSub = $sub;
                    $out[$name] = $typedSub;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|bool $schema
     * @param array<string, array<string, mixed>> $defs
     * @param list<FieldViolation> $violations
     */
    private function validateNode(
        mixed $value,
        array|bool $schema,
        array $defs,
        string $pointer,
        array &$violations,
    ): void {
        $effectivePointer = $pointer === '' ? '/' : $pointer;

        if (is_bool($schema)) {
            if (! $schema) {
                $violations[] = new FieldViolation($effectivePointer, 'schema_false', 'Schema explicitly forbids any value at this path.');
            }

            return;
        }

        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $resolved = $this->resolveLocalRef($schema['$ref'], $defs);
            if ($resolved === null) {
                $violations[] = new FieldViolation($effectivePointer, 'unresolved_ref', sprintf('Unresolved JSON Schema $ref "%s".', $schema['$ref']));

                return;
            }
            $this->validateNode($value, $resolved, $defs, $pointer, $violations);
        }

        if (array_key_exists('type', $schema)) {
            if (! $this->matchesTypeKeyword($value, $schema['type'])) {
                $expectedDesc = is_string($schema['type'])
                    ? $schema['type']
                    : (is_array($schema['type']) ? implode('|', array_map(static fn (mixed $t): string => is_string($t) ? $t : '?', $schema['type'])) : 'unknown');
                $violations[] = new FieldViolation(
                    $effectivePointer,
                    'type',
                    sprintf('Expected JSON type "%s", got "%s".', $expectedDesc, self::describeJsonType($value)),
                );

                return;
            }
        }

        if (array_key_exists('const', $schema) && ! self::jsonEquals($value, $schema['const'])) {
            $violations[] = new FieldViolation($effectivePointer, 'const', 'Value does not match required const constraint.');
        }

        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $matchedEnum = false;
            foreach ($schema['enum'] as $candidate) {
                if (self::jsonEquals($value, $candidate)) {
                    $matchedEnum = true;
                    break;
                }
            }
            if (! $matchedEnum) {
                $violations[] = new FieldViolation($effectivePointer, 'enum', 'Value is not one of the allowed enum options.');
            }
        }

        if (is_string($value)) {
            $this->validateStringKeywords($value, $schema, $effectivePointer, $violations);
        }

        if (is_int($value) || is_float($value)) {
            $this->validateNumericKeywords($value, $schema, $effectivePointer, $violations);
        }

        if ($this->shouldTreatAsList($value, $schema)) {
            /** @var list<mixed> $listVal */
            $listVal = is_array($value) ? array_values($value) : [];
            $this->validateArrayKeywords($listVal, $schema, $defs, $pointer, $effectivePointer, $violations);
        } elseif ($this->shouldTreatAsObject($value, $schema)) {
            $mapVal = $this->normalizeObjectMap($value);
            $this->validateObjectKeywords($mapVal, $schema, $defs, $pointer, $effectivePointer, $violations);
        }

        $this->validateCombinators($value, $schema, $defs, $pointer, $effectivePointer, $violations);
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<FieldViolation> $violations
     */
    private function validateStringKeywords(
        string $value,
        array $schema,
        string $pointer,
        array &$violations,
    ): void {
        $charLen = self::utf8Length($value);

        if (isset($schema['minLength']) && is_int($schema['minLength']) && $charLen < $schema['minLength']) {
            $violations[] = new FieldViolation($pointer, 'minLength', sprintf('String length %d is less than minLength %d.', $charLen, $schema['minLength']));
        }

        if (isset($schema['maxLength']) && is_int($schema['maxLength']) && $charLen > $schema['maxLength']) {
            $violations[] = new FieldViolation($pointer, 'maxLength', sprintf('String length %d exceeds maxLength %d.', $charLen, $schema['maxLength']));
        }

        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            $delimited = '/'.str_replace('/', '\/', $schema['pattern']).'/u';
            if (@preg_match($delimited, $value) !== 1) {
                $violations[] = new FieldViolation($pointer, 'pattern', 'String does not match required pattern.');
            }
        }

        if (isset($schema['format']) && is_string($schema['format'])) {
            $validFormat = match ($schema['format']) {
                'uuid' => preg_match(self::UUID_PATTERN, $value) === 1,
                'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                'uri', 'url' => filter_var($value, FILTER_VALIDATE_URL) !== false,
                'ipv4' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
                'ipv6' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
                'date' => preg_match(self::ISO_DATE_PATTERN, $value) === 1,
                'date-time' => preg_match(self::ISO_DATETIME_PATTERN, $value) === 1,
                default => true,
            };
            if (! $validFormat) {
                $violations[] = new FieldViolation($pointer, 'format', sprintf('String does not match format "%s".', $schema['format']));
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<FieldViolation> $violations
     */
    private function validateNumericKeywords(
        int|float $value,
        array $schema,
        string $pointer,
        array &$violations,
    ): void {
        if (isset($schema['minimum']) && (is_int($schema['minimum']) || is_float($schema['minimum'])) && $value < $schema['minimum']) {
            $violations[] = new FieldViolation($pointer, 'minimum', sprintf('Number must be >= %s.', (string) $schema['minimum']));
        }

        if (isset($schema['maximum']) && (is_int($schema['maximum']) || is_float($schema['maximum'])) && $value > $schema['maximum']) {
            $violations[] = new FieldViolation($pointer, 'maximum', sprintf('Number must be <= %s.', (string) $schema['maximum']));
        }

        if (isset($schema['exclusiveMinimum']) && (is_int($schema['exclusiveMinimum']) || is_float($schema['exclusiveMinimum'])) && $value <= $schema['exclusiveMinimum']) {
            $violations[] = new FieldViolation($pointer, 'exclusiveMinimum', sprintf('Number must be > %s.', (string) $schema['exclusiveMinimum']));
        }

        if (isset($schema['exclusiveMaximum']) && (is_int($schema['exclusiveMaximum']) || is_float($schema['exclusiveMaximum'])) && $value >= $schema['exclusiveMaximum']) {
            $violations[] = new FieldViolation($pointer, 'exclusiveMaximum', sprintf('Number must be < %s.', (string) $schema['exclusiveMaximum']));
        }

        if (isset($schema['multipleOf']) && (is_int($schema['multipleOf']) || is_float($schema['multipleOf'])) && $schema['multipleOf'] > 0) {
            $divisor = $schema['multipleOf'];
            $isMultiple = is_int($value) && is_int($divisor)
                ? ($value % $divisor === 0)
                : (abs(fmod((float) $value, (float) $divisor)) < 1e-9 || abs(abs(fmod((float) $value, (float) $divisor)) - (float) $divisor) < 1e-9);
            if (! $isMultiple) {
                $violations[] = new FieldViolation($pointer, 'multipleOf', sprintf('Number must be a multiple of %s.', (string) $divisor));
            }
        }
    }

    /**
     * Draft 2020-12 array keywords (`prefixItems`, `items`, `contains`, `minItems`, `maxItems`, `uniqueItems`).
     *
     * @param list<mixed> $items
     * @param array<string, mixed> $schema
     * @param array<string, array<string, mixed>> $defs
     * @param list<FieldViolation> $violations
     */
    private function validateArrayKeywords(
        array $items,
        array $schema,
        array $defs,
        string $basePointer,
        string $effectivePointer,
        array &$violations,
    ): void {
        $count = count($items);

        if (isset($schema['minItems']) && is_int($schema['minItems']) && $count < $schema['minItems']) {
            $violations[] = new FieldViolation($effectivePointer, 'minItems', sprintf('Array length %d is less than minItems %d.', $count, $schema['minItems']));
        }

        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && $count > $schema['maxItems']) {
            $violations[] = new FieldViolation($effectivePointer, 'maxItems', sprintf('Array length %d exceeds maxItems %d.', $count, $schema['maxItems']));
        }

        if (($schema['uniqueItems'] ?? false) === true) {
            for ($i = 0; $i < $count; ++$i) {
                for ($j = $i + 1; $j < $count; ++$j) {
                    if (self::jsonEquals($items[$i], $items[$j])) {
                        $violations[] = new FieldViolation($effectivePointer, 'uniqueItems', 'Array items must be unique.');
                        break 2;
                    }
                }
            }
        }

        $prefixCount = 0;
        if (isset($schema['prefixItems']) && is_array($schema['prefixItems']) && array_is_list($schema['prefixItems'])) {
            foreach ($schema['prefixItems'] as $idx => $subSchema) {
                if ($idx >= $count) {
                    break;
                }
                if (is_array($subSchema) || is_bool($subSchema)) {
                    /** @var array<string, mixed>|bool $typedSub */
                    $typedSub = $subSchema;
                    $this->validateNode($items[$idx], $typedSub, $defs, $basePointer.'/'.$idx, $violations);
                }
                ++$prefixCount;
            }
        }

        if (array_key_exists('items', $schema) && (is_array($schema['items']) || is_bool($schema['items']))) {
            /** @var array<string, mixed>|bool $itemsSchema */
            $itemsSchema = $schema['items'];
            for ($idx = $prefixCount; $idx < $count; ++$idx) {
                $this->validateNode($items[$idx], $itemsSchema, $defs, $basePointer.'/'.$idx, $violations);
            }
        }

        if (array_key_exists('contains', $schema) && (is_array($schema['contains']) || is_bool($schema['contains']))) {
            /** @var array<string, mixed>|bool $containsSchema */
            $containsSchema = $schema['contains'];
            $matches = 0;
            foreach ($items as $idx => $element) {
                $subViolations = [];
                $this->validateNode($element, $containsSchema, $defs, $basePointer.'/'.$idx, $subViolations);
                if ($subViolations === []) {
                    ++$matches;
                }
            }
            $minContains = isset($schema['minContains']) && is_int($schema['minContains']) ? $schema['minContains'] : 1;
            if ($matches < $minContains) {
                $violations[] = new FieldViolation($effectivePointer, 'contains', sprintf('Array contains %d matching items; expected at least %d.', $matches, $minContains));
            }
            if (isset($schema['maxContains']) && is_int($schema['maxContains']) && $matches > $schema['maxContains']) {
                $violations[] = new FieldViolation($effectivePointer, 'maxContains', sprintf('Array contains %d matching items; expected at most %d.', $matches, $schema['maxContains']));
            }
        }
    }

    /**
     * @param array<string, mixed> $objectMap
     * @param array<string, mixed> $schema
     * @param array<string, array<string, mixed>> $defs
     * @param list<FieldViolation> $violations
     */
    private function validateObjectKeywords(
        array $objectMap,
        array $schema,
        array $defs,
        string $basePointer,
        string $effectivePointer,
        array &$violations,
    ): void {
        $propCount = count($objectMap);

        if (isset($schema['minProperties']) && is_int($schema['minProperties']) && $propCount < $schema['minProperties']) {
            $violations[] = new FieldViolation($effectivePointer, 'minProperties', sprintf('Object has %d properties; minProperties is %d.', $propCount, $schema['minProperties']));
        }

        if (isset($schema['maxProperties']) && is_int($schema['maxProperties']) && $propCount > $schema['maxProperties']) {
            $violations[] = new FieldViolation($effectivePointer, 'maxProperties', sprintf('Object has %d properties; maxProperties is %d.', $propCount, $schema['maxProperties']));
        }

        if (isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $reqProp) {
                if (is_string($reqProp) && ! array_key_exists($reqProp, $objectMap)) {
                    $violations[] = new FieldViolation(
                        self::appendPointer($basePointer, $reqProp),
                        'required',
                        sprintf('Required property "%s" is missing.', $reqProp),
                    );
                }
            }
        }

        $declaredProperties = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : [];
        $patternProperties = isset($schema['patternProperties']) && is_array($schema['patternProperties']) ? $schema['patternProperties'] : [];

        foreach ($objectMap as $propKey => $propValue) {
            $propPointer = self::appendPointer($basePointer, $propKey);
            $matchedDeclaredOrPattern = false;

            if (isset($schema['propertyNames']) && (is_array($schema['propertyNames']) || is_bool($schema['propertyNames']))) {
                /** @var array<string, mixed>|bool $propNameSchema */
                $propNameSchema = $schema['propertyNames'];
                $this->validateNode($propKey, $propNameSchema, $defs, $propPointer, $violations);
            }

            if (array_key_exists($propKey, $declaredProperties)) {
                $matchedDeclaredOrPattern = true;
                $propSchema = $declaredProperties[$propKey];
                if (is_array($propSchema) || is_bool($propSchema)) {
                    /** @var array<string, mixed>|bool $typedPropSchema */
                    $typedPropSchema = $propSchema;
                    $this->validateNode($propValue, $typedPropSchema, $defs, $propPointer, $violations);
                }
            }

            foreach ($patternProperties as $pattern => $patSchema) {
                if (! is_string($pattern)) {
                    continue;
                }
                $delimited = '/'.str_replace('/', '\/', $pattern).'/u';
                if (@preg_match($delimited, $propKey) === 1) {
                    $matchedDeclaredOrPattern = true;
                    if (is_array($patSchema) || is_bool($patSchema)) {
                        /** @var array<string, mixed>|bool $typedPatSchema */
                        $typedPatSchema = $patSchema;
                        $this->validateNode($propValue, $typedPatSchema, $defs, $propPointer, $violations);
                    }
                }
            }

            if (! $matchedDeclaredOrPattern && array_key_exists('additionalProperties', $schema)) {
                $additional = $schema['additionalProperties'];
                if ($additional === false) {
                    $violations[] = new FieldViolation(
                        $propPointer,
                        'additionalProperties',
                        sprintf('Unknown property "%s" is not allowed.', $propKey),
                    );
                } elseif (is_array($additional)) {
                    /** @var array<string, mixed> $typedAdditional */
                    $typedAdditional = $additional;
                    $this->validateNode($propValue, $typedAdditional, $defs, $propPointer, $violations);
                }
            }
        }

        if (isset($schema['dependentRequired']) && is_array($schema['dependentRequired'])) {
            foreach ($schema['dependentRequired'] as $triggerProp => $deps) {
                if (! is_string($triggerProp) || ! array_key_exists($triggerProp, $objectMap) || ! is_array($deps)) {
                    continue;
                }
                foreach ($deps as $depProp) {
                    if (is_string($depProp) && ! array_key_exists($depProp, $objectMap)) {
                        $violations[] = new FieldViolation(
                            self::appendPointer($basePointer, $depProp),
                            'dependentRequired',
                            sprintf('Property "%s" is required when "%s" is present.', $depProp, $triggerProp),
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, array<string, mixed>> $defs
     * @param list<FieldViolation> $violations
     */
    private function validateCombinators(
        mixed $value,
        array $schema,
        array $defs,
        string $basePointer,
        string $effectivePointer,
        array &$violations,
    ): void {
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $sub) {
                if (is_array($sub) || is_bool($sub)) {
                    /** @var array<string, mixed>|bool $typedSub */
                    $typedSub = $sub;
                    $this->validateNode($value, $typedSub, $defs, $basePointer, $violations);
                }
            }
        }

        if (isset($schema['anyOf']) && is_array($schema['anyOf']) && $schema['anyOf'] !== []) {
            $matchedAny = false;
            foreach ($schema['anyOf'] as $sub) {
                if (! is_array($sub) && ! is_bool($sub)) {
                    continue;
                }
                /** @var array<string, mixed>|bool $typedSub */
                $typedSub = $sub;
                $branchViolations = [];
                $this->validateNode($value, $typedSub, $defs, $basePointer, $branchViolations);
                if ($branchViolations === []) {
                    $matchedAny = true;
                    break;
                }
            }
            if (! $matchedAny) {
                $violations[] = new FieldViolation($effectivePointer, 'anyOf', 'Value does not satisfy any branch of anyOf.');
            }
        }

        if (isset($schema['oneOf']) && is_array($schema['oneOf']) && $schema['oneOf'] !== []) {
            $matchCount = 0;
            foreach ($schema['oneOf'] as $sub) {
                if (! is_array($sub) && ! is_bool($sub)) {
                    continue;
                }
                /** @var array<string, mixed>|bool $typedSub */
                $typedSub = $sub;
                $branchViolations = [];
                $this->validateNode($value, $typedSub, $defs, $basePointer, $branchViolations);
                if ($branchViolations === []) {
                    ++$matchCount;
                }
            }
            if ($matchCount !== 1) {
                $violations[] = new FieldViolation($effectivePointer, 'oneOf', sprintf('Value matched %d branches of oneOf; expected exactly 1.', $matchCount));
            }
        }

        if (array_key_exists('not', $schema) && (is_array($schema['not']) || is_bool($schema['not']))) {
            /** @var array<string, mixed>|bool $notSchema */
            $notSchema = $schema['not'];
            $notViolations = [];
            $this->validateNode($value, $notSchema, $defs, $basePointer, $notViolations);
            if ($notViolations === []) {
                $violations[] = new FieldViolation($effectivePointer, 'not', 'Value must not match forbidden schema in "not".');
            }
        }

        if (array_key_exists('if', $schema) && (is_array($schema['if']) || is_bool($schema['if']))) {
            /** @var array<string, mixed>|bool $ifSchema */
            $ifSchema = $schema['if'];
            $ifViolations = [];
            $this->validateNode($value, $ifSchema, $defs, $basePointer, $ifViolations);
            if ($ifViolations === [] && array_key_exists('then', $schema) && (is_array($schema['then']) || is_bool($schema['then']))) {
                /** @var array<string, mixed>|bool $thenSchema */
                $thenSchema = $schema['then'];
                $this->validateNode($value, $thenSchema, $defs, $basePointer, $violations);
            } elseif ($ifViolations !== [] && array_key_exists('else', $schema) && (is_array($schema['else']) || is_bool($schema['else']))) {
                /** @var array<string, mixed>|bool $elseSchema */
                $elseSchema = $schema['else'];
                $this->validateNode($value, $elseSchema, $defs, $basePointer, $violations);
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $defs
     * @return array<string, mixed>|null
     */
    private function resolveLocalRef(string $ref, array $defs): ?array
    {
        foreach (['#/$defs/', '#/definitions/'] as $prefix) {
            if (str_starts_with($ref, $prefix)) {
                $key = substr($ref, strlen($prefix));

                return $defs[$key] ?? null;
            }
        }

        return null;
    }

    private function matchesTypeKeyword(mixed $value, mixed $typeSpec): bool
    {
        if (is_string($typeSpec)) {
            return $this->matchesSingleType($value, $typeSpec);
        }

        if (is_array($typeSpec)) {
            foreach ($typeSpec as $candidateType) {
                if (is_string($candidateType) && $this->matchesSingleType($value, $candidateType)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function matchesSingleType(mixed $value, string $type): bool
    {
        return match ($type) {
            'null' => $value === null,
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'string' => is_string($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => $value instanceof stdClass || (is_array($value) && ($value === [] || ! array_is_list($value))),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function shouldTreatAsList(mixed $value, array $schema): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        if ($value !== []) {
            return true;
        }

        // Empty PHP array `[]`: disambiguate between empty object `{}` vs empty array `[]` using schema hints
        $type = $schema['type'] ?? null;
        if ($type === 'object' || (is_array($type) && in_array('object', $type, true) && ! in_array('array', $type, true))) {
            return false;
        }

        if (isset($schema['properties']) || isset($schema['required']) || isset($schema['additionalProperties'])) {
            if ($type !== 'array') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function shouldTreatAsObject(mixed $value, array $schema): bool
    {
        if ($value instanceof stdClass) {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        if (! array_is_list($value)) {
            return true;
        }

        // `$value === []` when `shouldTreatAsList()` returned false
        return $value === [] && ! $this->shouldTreatAsList($value, $schema);
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeObjectMap(mixed $value): array
    {
        if ($value instanceof stdClass) {
            /** @var array<string, mixed> $vars */
            $vars = get_object_vars($value);

            return $vars;
        }

        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    private static function describeJsonType(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            $value instanceof stdClass => 'object',
            is_array($value) => array_is_list($value) ? 'array' : 'object',
            default => get_debug_type($value),
        };
    }

    private static function jsonEquals(mixed $a, mixed $b): bool
    {
        if (is_int($a) && is_float($b)) {
            return (float) $a === $b;
        }
        if (is_float($a) && is_int($b)) {
            return $a === (float) $b;
        }
        if (($a instanceof stdClass || is_array($a)) && ($b instanceof stdClass || is_array($b))) {
            $arrA = $a instanceof stdClass ? get_object_vars($a) : $a;
            $arrB = $b instanceof stdClass ? get_object_vars($b) : $b;
            if (array_is_list($arrA) !== array_is_list($arrB) || count($arrA) !== count($arrB)) {
                return false;
            }
            if (array_is_list($arrA)) {
                foreach ($arrA as $idx => $itemA) {
                    if (! array_key_exists($idx, $arrB) || ! self::jsonEquals($itemA, $arrB[$idx])) {
                        return false;
                    }
                }

                return true;
            }
            foreach ($arrA as $k => $itemA) {
                if (! array_key_exists($k, $arrB) || ! self::jsonEquals($itemA, $arrB[$k])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    private static function utf8Length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $matched = preg_match_all('/./us', $value);

        return is_int($matched) ? $matched : strlen($value);
    }

    private static function appendPointer(string $base, string $segment): string
    {
        $escaped = str_replace(['~', '/'], ['~0', '~1'], $segment);

        return $base.'/'.$escaped;
    }
}
