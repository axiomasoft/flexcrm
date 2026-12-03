<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\ValueObjects\FlsMaskingEngine;
use FlexCrm\Sdk\Access\FieldAccessMode;
use FlexCrm\Sdk\Entity\EntitySummaryItem;
use InvalidArgumentException;

/**
 * 4-contour Field-Level Security (FLS) enforcer covering Read (Contour 1),
 * Write Anti-Oracle (Contour 2), and Export/Print/MCP/RAG (Contour 4) (`ADR-N19`, `S11`).
 *
 * Strictly zero database I/O: write checks run in `Tx0` before reading any target record,
 * eliminating PATCH equality oracles.
 *
 * @phpstan-type FlsFieldRule FieldPolicyMode|FieldAccessMode|string|array{
 *     mode: FieldPolicyMode|FieldAccessMode|string,
 *     mask_pattern?: ?string,
 *     mask_strategy?: ?string,
 *     mask?: ?string,
 *     mandatory_system_visible?: bool,
 *     default?: mixed
 * }
 * @phpstan-type NormalizedFlsRule array{
 *     mode: FieldPolicyMode,
 *     mask_pattern: ?string
 * }
 */
final readonly class FieldPolicyEnforcer
{
    /** @var list<string> */
    public const array MANDATORY_SYSTEM_VISIBLE_FIELDS = ['id', 'entity_type', 'updated_at', 'version'];

    /** @var list<string> */
    private const array ALLOWED_AGGREGATES = ['SUM', 'AVG', 'MIN', 'MAX', 'COUNT'];

    /** @var list<string> */
    private const array STRUCTURAL_CONTAINERS = [
        'custom_fields',
        'summary',
        'entity_summary',
        'redacted_badge',
        'items',
        'data',
        'record',
        'records',
        'attributes',
    ];

    private const string IDENT_PATTERN = '/\A[a-zA-Z_][a-zA-Z0-9_]{0,62}\z/';

    private const string FIELD_KEY_PATTERN = '/\A[a-zA-Z_][a-zA-Z0-9_.-]{0,127}\z/';

    /**
     * Validates that mandatory system-visible fields (`id`, `entity_type`, `updated_at`, `version`)
     * are never downgraded to `Hidden` or `Masked` when saving a role FLS policy (S05 §3).
     *
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     */
    public function assertRolePolicyPreservesSystemFields(array|ResolvedFieldPolicy $policy): void
    {
        $normalized = $this->normalizePolicy($policy);

        foreach (self::MANDATORY_SYSTEM_VISIBLE_FIELDS as $systemField) {
            if (!isset($normalized[$systemField])) {
                continue;
            }
            if ($normalized[$systemField]['mode']->rank() < FieldPolicyMode::ReadOnly->rank()) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'access.system_field_cannot_be_restricted',
                    detail: sprintf('Mandatory system field "%s" cannot be configured as Hidden or Masked.', $systemField),
                    context: ['field' => $systemField],
                );
            }
        }
    }

    /**
     * Contour 1: builds SQL `SELECT` projection excluding `Hidden` columns, emitting
     * `custom_fields - ?::text[]` for JSONB `SmartProcesses`, and suppressing SQL
     * aggregates (`SUM`, `AVG`, `MIN`, `MAX`, `COUNT(col)`) on `Hidden`/`Masked` fields.
     *
     * @param list<string> $requestedColumns
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     * @param array<string, array{fn: string, field: string}> $requestedAggregates
     * @return array{
     *     entity_type: string,
     *     columns: list<string>,
     *     select_expressions: list<string>,
     *     excluded_hidden_columns: list<string>,
     *     masked_columns: list<string>,
     *     custom_fields_sql: ?string,
     *     hidden_custom_field_keys: list<string>,
     *     bindings: list<mixed>,
     *     aggregates: array<string, ?string>
     * }
     */
    #[\NoDiscard]
    public function buildSelectProjection(
        string $entityType,
        array $requestedColumns,
        array|ResolvedFieldPolicy $policy,
        array $requestedAggregates = [],
        bool $isSmartProcess = false,
    ): array {
        if (trim($entityType) === '') {
            throw new InvalidArgumentException('Entity type must not be empty.');
        }

        $normalized = $this->normalizePolicy($policy);
        $smartProcess = $isSmartProcess || str_starts_with($entityType, 'sp.');

        $columns = [];
        $selectExpressions = [];
        $excludedHidden = [];
        $maskedColumns = [];
        $bindings = [];

        $hiddenCustomKeys = $this->collectHiddenCustomFieldKeys($normalized, $smartProcess);
        $customFieldsSql = null;
        $customFieldsProjected = false;

        foreach ($requestedColumns as $column) {
            if ($column === 'custom_fields') {
                if ($hiddenCustomKeys !== []) {
                    $customFieldsSql = 'custom_fields - ?::text[]';
                    $columns[] = 'custom_fields';
                    $selectExpressions[] = 'custom_fields - ?::text[] AS "custom_fields"';
                    $bindings[] = self::encodePgTextArray($hiddenCustomKeys);
                } else {
                    $columns[] = 'custom_fields';
                    $selectExpressions[] = '"custom_fields"';
                }
                $customFieldsProjected = true;

                continue;
            }

            if (str_starts_with($column, 'custom_fields.')) {
                $cfKey = substr($column, strlen('custom_fields.'));
                $this->assertValidFieldKey($cfKey, 'custom field');
                $mode = $this->resolveMode($column, $normalized);
                if ($mode === FieldPolicyMode::Hidden) {
                    $excludedHidden[] = $column;
                    if (!in_array($cfKey, $hiddenCustomKeys, true)) {
                        $hiddenCustomKeys[] = $cfKey;
                    }
                } elseif ($mode === FieldPolicyMode::Masked) {
                    $maskedColumns[] = $column;
                }

                continue;
            }

            $this->assertValidSqlIdentifier($column, 'select column');
            $mode = $this->resolveMode($column, $normalized);

            if ($mode === FieldPolicyMode::Hidden) {
                $excludedHidden[] = $column;

                continue;
            }

            if ($mode === FieldPolicyMode::Masked) {
                $maskedColumns[] = $column;
            }

            $columns[] = $column;
            $selectExpressions[] = sprintf('"%s"', $column);
        }

        sort($hiddenCustomKeys, SORT_STRING);
        $hiddenCustomKeys = array_values(array_unique($hiddenCustomKeys));

        if ($smartProcess && !$customFieldsProjected && $hiddenCustomKeys !== []) {
            $customFieldsSql = 'custom_fields - ?::text[]';
            $columns[] = 'custom_fields';
            $selectExpressions[] = 'custom_fields - ?::text[] AS "custom_fields"';
            $bindings[] = self::encodePgTextArray($hiddenCustomKeys);
        }

        /** @var array<string, ?string> $aggregates */
        $aggregates = [];
        foreach ($requestedAggregates as $alias => $aggSpec) {
            $this->assertValidSqlIdentifier($alias, 'aggregate alias');
            $fn = strtoupper(trim($aggSpec['fn']));
            if (!in_array($fn, self::ALLOWED_AGGREGATES, true)) {
                throw new InvalidArgumentException(sprintf('Unsupported aggregate function "%s".', $aggSpec['fn']));
            }

            $aggField = trim($aggSpec['field']);
            if ($aggField === '*' && $fn === 'COUNT') {
                $aggregates[$alias] = sprintf('COUNT(*) AS "%s"', $alias);

                continue;
            }

            $this->assertValidSqlIdentifier($aggField, 'aggregate field');
            $mode = $this->resolveMode($aggField, $normalized);

            // S05 §3.1: SQL aggregation on Hidden or Masked fields is strictly forbidden (returns null).
            if ($mode->rank() < FieldPolicyMode::ReadOnly->rank()) {
                $aggregates[$alias] = null;

                continue;
            }

            $aggregates[$alias] = sprintf('%s("%s") AS "%s"', $fn, $aggField, $alias);
        }

        return [
            'entity_type' => $entityType,
            'columns' => $columns,
            'select_expressions' => $selectExpressions,
            'excluded_hidden_columns' => array_values(array_unique($excludedHidden)),
            'masked_columns' => array_values(array_unique($maskedColumns)),
            'custom_fields_sql' => $customFieldsSql,
            'hidden_custom_field_keys' => $hiddenCustomKeys,
            'bindings' => $bindings,
            'aggregates' => $aggregates,
        ];
    }

    /**
     * Contour 1 & Contour 4: recursively sanitizes a record, nested objects/collections,
     * and `EntitySummary`/`RedactedEntityBadge` payloads.
     *
     * - `Hidden` (0): key is completely unset (NEVER `null`); added to `meta.redacted_fields`
     *   ONLY in UI context (`!$isExportContext && !$isRagContext`), omitted completely in exports/MCP/RAG.
     * - `Masked` (1): formatted irreversibly via `FlsMaskingEngine::mask()`; omitted completely in RAG (`$isRagContext === true`).
     * - `ReadOnly` (2) / `ReadWrite` (3): full value preserved (+ `editable: false|true` in UI metadata).
     *
     * @param array<array-key, mixed> $record
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     * @return array<array-key, mixed>
     */
    #[\NoDiscard]
    public function sanitizeRecord(
        string $entityType,
        array $record,
        array|ResolvedFieldPolicy $policy,
        bool $isExportContext = false,
        bool $isRagContext = false,
    ): array {
        if (trim($entityType) === '') {
            throw new InvalidArgumentException('Entity type must not be empty.');
        }

        $normalized = $this->normalizePolicy($policy);
        /** @var array<string, true> $redactedFields */
        $redactedFields = [];
        /** @var array<string, array{mode: string, editable: bool}> $fieldMetadata */
        $fieldMetadata = [];

        $existingMeta = null;
        if (array_key_exists('meta', $record) && is_array($record['meta'])) {
            $existingMeta = $record['meta'];
            unset($record['meta']);
        }

        $sanitized = $this->sanitizeNode(
            $record,
            $normalized,
            '',
            $isExportContext,
            $isRagContext,
            $redactedFields,
            $fieldMetadata,
        );

        if (!$isExportContext && !$isRagContext) {
            $meta = $existingMeta ?? [];
            $redactedList = array_keys($redactedFields);
            sort($redactedList, SORT_STRING);
            ksort($fieldMetadata, SORT_STRING);

            if ($redactedList !== []) {
                $existingRedacted = is_array($meta['redacted_fields'] ?? null)
                    ? array_values(array_filter($meta['redacted_fields'], static fn (mixed $v): bool => is_string($v) && $v !== ''))
                    : [];
                $mergedRedacted = array_values(array_unique(array_merge($existingRedacted, $redactedList)));
                sort($mergedRedacted, SORT_STRING);
                $meta['redacted_fields'] = $mergedRedacted;
            } elseif (!array_key_exists('redacted_fields', $meta)) {
                $meta['redacted_fields'] = [];
            }

            if ($fieldMetadata !== []) {
                $meta['field_metadata'] = $fieldMetadata;
            }

            $sanitized['meta'] = $meta;
        }

        return $sanitized;
    }

    /**
     * Filters export column headers (CSV/XLSX/Typst/RAG), completely omitting `Hidden` headers
     * (and `Masked` headers when `$isRagContext === true`).
     *
     * @param list<string> $requestedHeaders
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     * @return list<string>
     */
    #[\NoDiscard]
    public function exportHeaders(
        array $requestedHeaders,
        array|ResolvedFieldPolicy $policy,
        bool $isRagContext = false,
    ): array {
        $normalized = $this->normalizePolicy($policy);
        $minRank = $isRagContext ? FieldPolicyMode::ReadOnly->rank() : FieldPolicyMode::Masked->rank();

        $allowed = [];
        foreach ($requestedHeaders as $header) {
            $mode = $this->resolveMode($header, $normalized);
            if ($mode->rank() >= $minRank) {
                $allowed[] = $header;
            }
        }

        return $allowed;
    }

    /**
     * Nullifies any aggregate value whose underlying field is `Hidden` or `Masked` (S05 §3.1).
     *
     * @param array<string, array{field: string, value: mixed}> $aggregates
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function sanitizeAggregates(
        array $aggregates,
        array|ResolvedFieldPolicy $policy,
    ): array {
        $normalized = $this->normalizePolicy($policy);
        $result = [];

        foreach ($aggregates as $alias => $entry) {
            $mode = $this->resolveMode($entry['field'], $normalized);
            $result[$alias] = $mode->rank() >= FieldPolicyMode::ReadOnly->rank() ? $entry['value'] : null;
        }

        return $result;
    }

    /**
     * Projects an `EntitySummaryItem` preview card under FLS (Contour 1, S05 §3.1).
     *
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     */
    #[\NoDiscard]
    public function sanitizeEntitySummary(
        EntitySummaryItem $summary,
        array|ResolvedFieldPolicy $policy,
        bool $isRagContext = false,
    ): EntitySummaryItem {
        if ($summary->redactedBadge) {
            return $summary;
        }

        $normalized = $this->normalizePolicy($policy);

        $subtitle = $summary->subtitle;
        if ($subtitle !== null) {
            $subMode = $this->resolveMode('subtitle', $normalized);
            if ($subMode === FieldPolicyMode::Hidden || ($isRagContext && $subMode === FieldPolicyMode::Masked)) {
                $subtitle = null;
            } elseif ($subMode === FieldPolicyMode::Masked) {
                $subtitle = FlsMaskingEngine::mask($subtitle, $this->resolveMaskPattern('subtitle', $normalized));
            }
        }

        $statusBadge = $summary->statusBadge;
        if ($statusBadge !== null) {
            $statusMode = $this->resolveMode('status_badge', $normalized);
            if ($statusMode === FieldPolicyMode::Hidden || ($isRagContext && $statusMode === FieldPolicyMode::Masked)) {
                $statusBadge = null;
            } elseif ($statusMode === FieldPolicyMode::Masked) {
                $statusBadge = FlsMaskingEngine::mask($statusBadge, $this->resolveMaskPattern('status_badge', $normalized));
            }
        }

        $title = $summary->title;
        $titleMode = $this->resolveMode('title', $normalized);
        if ($titleMode === FieldPolicyMode::Masked) {
            $title = FlsMaskingEngine::maskNonNull($title, $this->resolveMaskPattern('title', $normalized));
        }

        return new EntitySummaryItem(
            ref: $summary->ref,
            title: $title,
            subtitle: $subtitle,
            statusBadge: $statusBadge,
            updatedAtIso: $summary->updatedAtIso,
            aclVersion: $summary->aclVersion,
            redactedBadge: false,
        );
    }

    /**
     * Contour 2: Write Anti-Oracle guard executed strictly in `Tx0` BEFORE loading the record from DB.
     *
     * Rejects ANY provided field whose FLS mode is `Hidden`, `Masked`, or `ReadOnly` with
     * `403 access.fls_field_write_denied` — NEVER comparing the incoming value against persisted DB state.
     *
     * On stage transitions (`$isStageTransition === true`): any currently-empty `required_on_stage` field
     * with mode `Hidden`, `Masked`, or `ReadOnly` fails closed with `422 access.restricted_required_field`
     * (reporting only the blocker field key, NEVER its value).
     *
     * @param list<string> $providedFieldKeys Field keys present in the caller's CREATE/PATCH payload.
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     * @param list<string> $requiredOnStageKeys Currently-empty fields required for the target stage.
     */
    public function assertWritableOrFail(
        string $entityType,
        array $providedFieldKeys,
        array|ResolvedFieldPolicy $policy,
        bool $isStageTransition = false,
        array $requiredOnStageKeys = [],
    ): void {
        if (trim($entityType) === '') {
            throw new InvalidArgumentException('Entity type must not be empty.');
        }

        $normalized = $this->normalizePolicy($policy);

        foreach ($providedFieldKeys as $fieldKey) {
            $mode = $this->resolveMode($fieldKey, $normalized);
            if ($mode !== FieldPolicyMode::ReadWrite) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.fls_field_write_denied',
                    detail: sprintf('Field "%s" on "%s" cannot be written under the active FLS policy.', $fieldKey, $entityType),
                    context: [
                        'entity_type' => $entityType,
                        'field' => $fieldKey,
                    ],
                );
            }
        }

        if ($isStageTransition) {
            foreach ($requiredOnStageKeys as $requiredKey) {
                $mode = $this->resolveMode($requiredKey, $normalized);
                if ($mode !== FieldPolicyMode::ReadWrite) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'access.restricted_required_field',
                        detail: sprintf('Stage transition blocked: required field "%s" is restricted for the active role.', $requiredKey),
                        context: [
                            'entity_type' => $entityType,
                            'field' => $requiredKey,
                        ],
                    );
                }

                if (!in_array($requiredKey, $providedFieldKeys, true)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'validation.required_on_stage',
                        detail: sprintf('Stage transition requires field "%s" to be provided.', $requiredKey),
                        context: [
                            'entity_type' => $entityType,
                            'field' => $requiredKey,
                        ],
                    );
                }
            }
        }
    }

    /**
     * Bulk update / import Contour 2 guard: rejects the entire batch in `Tx0` before opening `Tx1`
     * if any row attempts to write a `Hidden`, `Masked`, or `ReadOnly` field.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     */
    public function assertBatchWritableOrFail(
        string $entityType,
        array $rows,
        array|ResolvedFieldPolicy $policy,
    ): void {
        foreach ($rows as $row) {
            $keys = self::extractProvidedFieldKeys($row);
            $this->assertWritableOrFail($entityType, $keys, $policy);
        }
    }

    /**
     * Extracts provided field keys from a request payload array or DTO object without reading
     * or comparing against persisted values (zero equality oracle).
     *
     * @param array<array-key, mixed>|object $payload
     * @param list<string> $ignoredTransportKeys
     * @return list<string>
     */
    #[\NoDiscard]
    public static function extractProvidedFieldKeys(array|object $payload, array $ignoredTransportKeys = []): array
    {
        $raw = is_object($payload) ? get_object_vars($payload) : $payload;
        $ignored = array_flip($ignoredTransportKeys);
        $keys = [];

        self::collectProvidedKeys($raw, '', $ignored, $keys);

        return array_values(array_unique($keys));
    }

    /**
     * Resolves normalized policy map (`field => ['mode' => FieldPolicyMode, 'mask_pattern' => ?string]`).
     *
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     * @return array<string, NormalizedFlsRule>
     */
    #[\NoDiscard]
    public function normalizePolicy(array|ResolvedFieldPolicy $policy): array
    {
        /** @var array<string, NormalizedFlsRule> $rules */
        $rules = [];

        if ($policy instanceof ResolvedFieldPolicy) {
            foreach ($policy->rules as $field => $rule) {
                $rules[$field] = [
                    'mode' => $rule['mode'],
                    'mask_pattern' => $rule['mask'] ?? null,
                ];
            }

            return $rules;
        }

        foreach ($policy as $field => $spec) {
            $rules[$field] = $this->parseFieldRule($spec);
        }

        // Enforce parent-restricted inheritance: if ancestor is Hidden or Masked, child becomes Hidden.
        foreach ($rules as $field => $_) {
            $segments = explode('.', $field);
            array_pop($segments);
            while ($segments !== []) {
                $parent = implode('.', $segments);
                if (isset($rules[$parent]) && $rules[$parent]['mode']->rank() < FieldPolicyMode::ReadOnly->rank()) {
                    $rules[$field] = [
                        'mode' => FieldPolicyMode::Hidden,
                        'mask_pattern' => null,
                    ];
                    break;
                }
                array_pop($segments);
            }
        }

        return $rules;
    }

    /**
     * Resolves the effective `FieldPolicyMode` for a field key (fail-closed `Hidden` on missing keys,
     * except mandatory system-visible fields which default to `ReadOnly`).
     *
     * @param array<string, NormalizedFlsRule> $normalized
     */
    #[\NoDiscard]
    public function resolveMode(string $fieldKey, array $normalized): FieldPolicyMode
    {
        // Check ancestor restrictions first (fail-closed inheritance).
        if (str_contains($fieldKey, '.')) {
            $segments = explode('.', $fieldKey);
            array_pop($segments);
            while ($segments !== []) {
                $parent = implode('.', $segments);
                if (isset($normalized[$parent]) && $normalized[$parent]['mode']->rank() < FieldPolicyMode::ReadOnly->rank()) {
                    return FieldPolicyMode::Hidden;
                }
                array_pop($segments);
            }
        }

        if (isset($normalized[$fieldKey])) {
            return $normalized[$fieldKey]['mode'];
        }

        if (in_array($fieldKey, self::MANDATORY_SYSTEM_VISIBLE_FIELDS, true)) {
            return FieldPolicyMode::ReadOnly;
        }

        return FieldPolicyMode::Hidden;
    }

    /**
     * @param array<string, NormalizedFlsRule> $normalized
     */
    public function resolveMaskPattern(string $fieldKey, array $normalized): ?string
    {
        return $normalized[$fieldKey]['mask_pattern'] ?? null;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, NormalizedFlsRule> $normalized
     * @param array<string, true> $redactedFields
     * @param array<string, array{mode: string, editable: bool}> $fieldMetadata
     * @return array<array-key, mixed>
     */
    private function sanitizeNode(
        array $node,
        array $normalized,
        string $prefix,
        bool $isExportContext,
        bool $isRagContext,
        array &$redactedFields,
        array &$fieldMetadata,
    ): array {
        $isList = array_is_list($node);
        $output = [];

        foreach ($node as $key => $value) {
            if (is_int($key)) {
                if ($value instanceof EntitySummaryItem) {
                    $output[] = $this->sanitizeEntitySummary($value, $this->toPolicyArray($normalized), $isRagContext);
                } elseif (is_array($value)) {
                    $output[] = $this->sanitizeNode(
                        $value,
                        $normalized,
                        '',
                        $isExportContext,
                        $isRagContext,
                        $redactedFields,
                        $fieldMetadata,
                    );
                } else {
                    $output[] = $value;
                }

                continue;
            }

            $fullPath = $prefix === '' ? $key : $prefix.'.'.$key;
            $hasExplicitFull = array_key_exists($fullPath, $normalized);
            $hasExplicitLeaf = $prefix !== '' && array_key_exists($key, $normalized);

            if ($value instanceof EntitySummaryItem) {
                $mode = $this->resolveNodeMode($fullPath, $key, $normalized, $hasExplicitFull, $hasExplicitLeaf);
                if ($mode === FieldPolicyMode::Hidden && !$this->isStructuralContainer($key, $fullPath, $normalized)) {
                    $redactedFields[$fullPath] = true;

                    continue;
                }
                $output[$key] = $this->sanitizeEntitySummary($value, $this->toPolicyArray($normalized), $isRagContext);

                continue;
            }

            if (is_array($value)) {
                if ($hasExplicitFull && $normalized[$fullPath]['mode'] === FieldPolicyMode::Hidden) {
                    $redactedFields[$fullPath] = true;

                    continue;
                }

                if ($hasExplicitFull && $normalized[$fullPath]['mode'] === FieldPolicyMode::Masked) {
                    if ($isRagContext) {
                        continue;
                    }
                    $output[$key] = FlsMaskingEngine::maskNonNull($value, $normalized[$fullPath]['mask_pattern']);
                    $fieldMetadata[$fullPath] = ['mode' => FieldPolicyMode::Masked->value, 'editable' => false];

                    continue;
                }

                $isRecordCollection = $value !== [] && array_is_list($value) && $this->containsStructuredEntries($value);
                $isNestedObject = $value !== [] && !array_is_list($value);

                if ($isRecordCollection || ($isNestedObject && ($this->hasChildRules($fullPath, $normalized) || $this->isStructuralContainer($key, $fullPath, $normalized)))) {
                    $childPrefix = $isRecordCollection ? '' : $fullPath;
                    $sanitizedChildren = $this->sanitizeNode(
                        $value,
                        $normalized,
                        $childPrefix,
                        $isExportContext,
                        $isRagContext,
                        $redactedFields,
                        $fieldMetadata,
                    );
                    if ($sanitizedChildren !== [] || $hasExplicitFull) {
                        $output[$key] = $sanitizedChildren;
                    }

                    continue;
                }

                if ($isNestedObject && $hasExplicitFull && $normalized[$fullPath]['mode']->rank() >= FieldPolicyMode::ReadOnly->rank()) {
                    $output[$key] = $this->sanitizeVisibleNestedMap(
                        $value,
                        $normalized,
                        $fullPath,
                        $isRagContext,
                        $redactedFields,
                    );
                    $fieldMetadata[$fullPath] = [
                        'mode' => $normalized[$fullPath]['mode']->value,
                        'editable' => $normalized[$fullPath]['mode'] === FieldPolicyMode::ReadWrite,
                    ];

                    continue;
                }
            }

            $resolvedKey = $hasExplicitFull ? $fullPath : ($hasExplicitLeaf ? $key : $fullPath);
            $mode = $this->resolveNodeMode($fullPath, $key, $normalized, $hasExplicitFull, $hasExplicitLeaf);

            if ($mode === FieldPolicyMode::Hidden) {
                $redactedFields[$fullPath] = true;

                continue;
            }

            if ($mode === FieldPolicyMode::Masked) {
                if ($isRagContext) {
                    continue;
                }
                $maskPattern = $normalized[$resolvedKey]['mask_pattern'] ?? null;
                $output[$key] = FlsMaskingEngine::mask($value, $maskPattern);
                $fieldMetadata[$fullPath] = [
                    'mode' => FieldPolicyMode::Masked->value,
                    'editable' => false,
                ];

                continue;
            }

            $output[$key] = $value;
            $fieldMetadata[$fullPath] = [
                'mode' => $mode->value,
                'editable' => $mode === FieldPolicyMode::ReadWrite,
            ];
        }

        return $isList ? array_values($output) : $output;
    }

    /**
     * Recursively strips explicitly Hidden and masks explicitly Masked keys inside an
     * explicitly readable (`ReadOnly`/`ReadWrite`) nested associative map while preserving
     * undeclared non-sensitive keys.
     *
     * @param array<array-key, mixed> $map
     * @param array<string, NormalizedFlsRule> $normalized
     * @param array<string, true> $redactedFields
     * @return array<array-key, mixed>
     */
    private function sanitizeVisibleNestedMap(
        array $map,
        array $normalized,
        string $prefix,
        bool $isRagContext,
        array &$redactedFields,
    ): array {
        $out = [];
        foreach ($map as $childKey => $childValue) {
            if (!is_string($childKey)) {
                $out[$childKey] = is_array($childValue)
                    ? $this->sanitizeVisibleNestedMap($childValue, $normalized, $prefix, $isRagContext, $redactedFields)
                    : $childValue;

                continue;
            }

            $childPath = $prefix.'.'.$childKey;
            $rule = $normalized[$childPath] ?? $normalized[$childKey] ?? null;

            if ($rule !== null && $rule['mode'] === FieldPolicyMode::Hidden) {
                $redactedFields[$childPath] = true;

                continue;
            }

            if ($rule !== null && $rule['mode'] === FieldPolicyMode::Masked) {
                if ($isRagContext) {
                    continue;
                }
                $out[$childKey] = FlsMaskingEngine::mask($childValue, $rule['mask_pattern']);

                continue;
            }

            $out[$childKey] = is_array($childValue)
                ? $this->sanitizeVisibleNestedMap($childValue, $normalized, $childPath, $isRagContext, $redactedFields)
                : $childValue;
        }

        return $out;
    }

    /**
     * @param array<string, NormalizedFlsRule> $normalized
     */
    private function resolveNodeMode(
        string $fullPath,
        string $leafKey,
        array $normalized,
        bool $hasExplicitFull,
        bool $hasExplicitLeaf,
    ): FieldPolicyMode {
        if ($hasExplicitFull) {
            return $this->resolveMode($fullPath, $normalized);
        }

        if ($hasExplicitLeaf) {
            // Respect hidden ancestor even when falling back to leaf policy (e.g. inside `summary`/`custom_fields`).
            if (str_contains($fullPath, '.')) {
                $segments = explode('.', $fullPath);
                array_pop($segments);
                while ($segments !== []) {
                    $parent = implode('.', $segments);
                    if (isset($normalized[$parent]) && $normalized[$parent]['mode']->rank() < FieldPolicyMode::ReadOnly->rank()) {
                        return FieldPolicyMode::Hidden;
                    }
                    array_pop($segments);
                }
            }

            return $normalized[$leafKey]['mode'];
        }

        if (in_array($leafKey, self::MANDATORY_SYSTEM_VISIBLE_FIELDS, true)) {
            return FieldPolicyMode::ReadOnly;
        }

        return FieldPolicyMode::Hidden;
    }

    /**
     * @param array<string, NormalizedFlsRule> $normalized
     */
    private function hasChildRules(string $prefix, array $normalized): bool
    {
        $needle = $prefix.'.';
        foreach ($normalized as $field => $_) {
            if (str_starts_with($field, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, NormalizedFlsRule> $normalized
     */
    private function isStructuralContainer(string $leafKey, string $fullPath, array $normalized): bool
    {
        if (in_array($leafKey, self::STRUCTURAL_CONTAINERS, true)) {
            return true;
        }

        return $this->hasChildRules($fullPath, $normalized);
    }

    /**
     * @param list<mixed> $items
     */
    private function containsStructuredEntries(array $items): bool
    {
        foreach ($items as $item) {
            if (is_array($item) || $item instanceof EntitySummaryItem) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param FlsFieldRule $spec
     * @return NormalizedFlsRule
     */
    private function parseFieldRule(FieldPolicyMode|FieldAccessMode|string|array $spec): array
    {
        if ($spec instanceof FieldPolicyMode) {
            return ['mode' => $spec, 'mask_pattern' => null];
        }

        if ($spec instanceof FieldAccessMode) {
            return ['mode' => self::fromSdkMode($spec), 'mask_pattern' => null];
        }

        if (is_string($spec)) {
            return ['mode' => self::parseModeString($spec), 'mask_pattern' => null];
        }

        $rawMode = $spec['mode'];
        $mode = match (true) {
            $rawMode instanceof FieldPolicyMode => $rawMode,
            $rawMode instanceof FieldAccessMode => self::fromSdkMode($rawMode),
            default => self::parseModeString($rawMode),
        };

        $pattern = $spec['mask_pattern'] ?? $spec['mask_strategy'] ?? $spec['mask'] ?? null;

        return [
            'mode' => $mode,
            'mask_pattern' => is_string($pattern) && trim($pattern) !== '' ? trim($pattern) : null,
        ];
    }

    private static function fromSdkMode(FieldAccessMode $mode): FieldPolicyMode
    {
        return match ($mode) {
            FieldAccessMode::HIDDEN => FieldPolicyMode::Hidden,
            FieldAccessMode::MASKED => FieldPolicyMode::Masked,
            FieldAccessMode::READ_ONLY => FieldPolicyMode::ReadOnly,
            FieldAccessMode::EDITABLE => FieldPolicyMode::ReadWrite,
        };
    }

    private static function parseModeString(string $raw): FieldPolicyMode
    {
        $normalized = strtolower(trim($raw));

        return match ($normalized) {
            'hidden' => FieldPolicyMode::Hidden,
            'masked' => FieldPolicyMode::Masked,
            'read_only', 'readonly' => FieldPolicyMode::ReadOnly,
            'read_write', 'readwrite', 'editable' => FieldPolicyMode::ReadWrite,
            default => throw new InvalidArgumentException(sprintf('Unknown FLS mode "%s".', $raw)),
        };
    }

    /**
     * @param array<string, NormalizedFlsRule> $normalized
     * @return list<string>
     */
    private function collectHiddenCustomFieldKeys(array $normalized, bool $smartProcess): array
    {
        $hidden = [];
        foreach ($normalized as $field => $rule) {
            if ($rule['mode'] !== FieldPolicyMode::Hidden) {
                continue;
            }
            if (str_starts_with($field, 'custom_fields.')) {
                $key = substr($field, strlen('custom_fields.'));
                $this->assertValidFieldKey($key, 'hidden custom field');
                $hidden[] = $key;
            } elseif ($smartProcess && !str_contains($field, '.')) {
                $this->assertValidFieldKey($field, 'hidden custom field');
                $hidden[] = $field;
            }
        }

        sort($hidden, SORT_STRING);

        return array_values(array_unique($hidden));
    }

    /**
     * @param array<string, NormalizedFlsRule> $normalized
     * @return array<string, array{mode: FieldPolicyMode, mask_pattern: ?string}>
     */
    private function toPolicyArray(array $normalized): array
    {
        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $raw
     * @param array<string, int> $ignored
     * @param list<string> $keys
     */
    private static function collectProvidedKeys(array $raw, string $prefix, array $ignored, array &$keys): void
    {
        foreach ($raw as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $path = $prefix === '' ? $key : $prefix.'.'.$key;
            if (isset($ignored[$key]) || isset($ignored[$path])) {
                continue;
            }

            if ($key === 'custom_fields' && is_array($value) && !array_is_list($value)) {
                self::collectProvidedKeys($value, $path, $ignored, $keys);

                continue;
            }

            $keys[] = $path;
        }
    }

    /**
     * @param list<string> $values
     */
    private static function encodePgTextArray(array $values): string
    {
        if ($values === []) {
            return '{}';
        }

        return '{'.implode(',', $values).'}';
    }

    private function assertValidSqlIdentifier(string $identifier, string $label): void
    {
        if (preg_match(self::IDENT_PATTERN, $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier for %s: "%s".', $label, $identifier));
        }
    }

    private function assertValidFieldKey(string $fieldKey, string $label): void
    {
        if (preg_match(self::FIELD_KEY_PATTERN, $fieldKey) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid field key for %s: "%s".', $label, $fieldKey));
        }
    }
}
