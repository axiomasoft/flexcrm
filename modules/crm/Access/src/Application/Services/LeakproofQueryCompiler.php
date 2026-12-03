<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledQueryPlan;
use FlexCrm\Modules\Access\Domain\ValueObjects\SavedViewSanitizationResult;
use InvalidArgumentException;

/**
 * Contour 3 Anti-Oracle Leakproof Query Compiler (`ADR-N19`, S05 §3.3 & §3.5).
 *
 * Enforces:
 * 1. Immediate `403 access.fls_oracle_blocked` on any `WHERE`/`ORDER BY`/`GROUP BY`/`HAVING`/aggregate
 *    referencing a `Hidden` or `Masked` field.
 * 2. Safe shared `SavedView` sanitization: `403 access.saved_view_filter_restricted` on restricted
 *    filter fields (before any `COUNT(*)`), silent removal of `Hidden` display columns, silent removal
 *    of `Hidden`/`Masked` sorts with deterministic fallback `ORDER BY id DESC`, and masked retention of
 *    `Masked` display columns.
 * 3. Strict PG 19 leakproof compilation for `SmartProcesses` (`sp.*`): filters & sorts map strictly to
 *    the 40 typed `sp_items` columns (`slot_num_1..10`, `slot_str_1..10`, `slot_ts_1..10`, `slot_uuid_1..10`)
 *    or `smart_process.sp_field_eav_index`; non-leakproof `custom_fields->>` is unconditionally rejected.
 * 4. Adaptive `DepartmentTree` compilation: `department_id = ANY(?::uuid[])` when `<= 128` departments,
 *    and `dept_path <@ ?::ext.ltree` when `> 128` departments.
 * 5. Anti-oracle FTS predicate `AND field_key = ANY(?::text[])` over strictly `ReadOnly`/`ReadWrite` fields.
 *
 * @phpstan-import-type FlsFieldRule from FieldPolicyEnforcer
 * @phpstan-import-type NormalizedFlsRule from FieldPolicyEnforcer
 * @phpstan-type FilterClause array{
 *     field: string,
 *     op: string,
 *     value?: mixed
 * }
 * @phpstan-type FilterGroup array{
 *     combinator: string,
 *     items: list<array<string, mixed>>
 * }
 * @phpstan-type SortClause array{
 *     field: string,
 *     direction?: string
 * }
 * @phpstan-type AggregateClause array{
 *     alias: string,
 *     fn: string,
 *     field: string
 * }
 * @phpstan-type HavingClause array{
 *     fn: string,
 *     field: string,
 *     op: string,
 *     value: mixed
 * }
 * @phpstan-type QuerySpecInput array{
 *     entity_type: string,
 *     select?: list<string>,
 *     filters?: list<FilterClause>,
 *     sorts?: list<SortClause>,
 *     group_by?: list<string>,
 *     having?: list<HavingClause>,
 *     aggregates?: list<AggregateClause>,
 *     smart_process_slot_map?: array<string, string>,
 *     smart_process_eav_fields?: array<string, string>,
 *     fts_query?: ?string
 * }
 * @phpstan-type AuthzContextInput AuthzContextToken|array{
 *     fls_policy?: array<string, FlsFieldRule>|ResolvedFieldPolicy,
 *     fls_policy_map?: array<string, array<string, FlsFieldRule>>,
 *     visible_dept_ids?: list<string>,
 *     org_scope_ltree?: ?string
 * }
 * @phpstan-type SavedViewSpecInput array{
 *     entity_type: string,
 *     filters?: list<array<string, mixed>>,
 *     columns?: list<string>,
 *     sorts?: list<SortClause>
 * }
 */
final readonly class LeakproofQueryCompiler
{
    public const int DEPARTMENT_IN_LIST_THRESHOLD = 128;

    private const string SP_LEAKPROOF_SLOT_PATTERN = '/\Aslot_(?:num|str|ts|uuid)_(?:[1-9]|10)\z/';

    private const string IDENT_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    private const string FIELD_KEY_PATTERN = '/\A[a-zA-Z_][a-zA-Z0-9_.-]{0,127}\z/';

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private const string LTREE_PATTERN = '/\A[A-Za-z0-9_]{1,256}(?:\.[A-Za-z0-9_]{1,256})*\z/';

    private const string NON_LEAKPROOF_JSONB_PATTERN = '/(?:->|->>|#>|#>>|jsonb_extract_path|custom_fields\s*->>?)/i';

    /** @var list<string> */
    private const array SP_NATIVE_SYSTEM_COLUMNS = [
        'id',
        'company_id',
        'process_type_id',
        'pipeline_id',
        'stage_id',
        'owner_user_id',
        'department_id',
        'dept_path',
        'title',
        'version',
        'created_at',
        'updated_at',
    ];

    /** @var list<string> */
    private const array ALLOWED_EAV_VALUE_COLUMNS = [
        'val_text',
        'val_num',
        'val_decimal',
        'val_ts',
        'val_uuid',
        'val_bool',
    ];

    /** @var list<string> */
    private const array ALLOWED_AGGREGATES = ['SUM', 'AVG', 'MIN', 'MAX', 'COUNT'];

    /** @var array<string, string> */
    private const array OPERATOR_MAP = [
        '=' => '=',
        'eq' => '=',
        '!=' => '<>',
        '<>' => '<>',
        'ne' => '<>',
        '>' => '>',
        'gt' => '>',
        '>=' => '>=',
        'gte' => '>=',
        '<' => '<',
        'lt' => '<',
        '<=' => '<=',
        'lte' => '<=',
        'between' => 'BETWEEN',
        'like' => 'LIKE',
        'ilike' => 'ILIKE',
        'in' => 'IN',
        'not_in' => 'NOT IN',
        'not in' => 'NOT IN',
        'is_null' => 'IS NULL',
        'is null' => 'IS NULL',
        'is_not_null' => 'IS NOT NULL',
        'is not null' => 'IS NOT NULL',
    ];

    public function __construct(
        private FieldPolicyEnforcer $fieldPolicyEnforcer = new FieldPolicyEnforcer(),
    ) {}

    /**
     * Compiles a leakproof, anti-oracle SQL query plan for the active principal.
     *
     * @param QuerySpecInput $spec
     * @param AuthzContextInput $authz
     */
    #[\NoDiscard]
    public function compile(array $spec, AuthzContextToken|array $authz): CompiledQueryPlan
    {
        $entityType = trim($spec['entity_type']);
        if ($entityType === '') {
            throw new InvalidArgumentException('QuerySpec entity_type must not be empty.');
        }

        $isSmartProcess = str_starts_with($entityType, 'sp.');
        [$policyInput, $visibleDeptIds, $orgScopeLtree] = $this->extractAuthz($entityType, $authz);
        $normalized = $this->fieldPolicyEnforcer->normalizePolicy($policyInput);

        $slotMap = $spec['smart_process_slot_map'] ?? [];
        $eavMap = $spec['smart_process_eav_fields'] ?? [];

        // Validate all configured slot mappings up-front against non-leakproof JSONB expressions.
        foreach ($slotMap as $fieldKey => $slotColumn) {
            $this->assertNoNonLeakproofJsonb($fieldKey, $entityType, 'smart_process_slot_map');
            $this->assertNoNonLeakproofJsonb($slotColumn, $entityType, 'smart_process_slot_map');
            if (preg_match(self::SP_LEAKPROOF_SLOT_PATTERN, $slotColumn) !== 1) {
                throw $this->leakproofViolation($entityType, $slotColumn, 'smart_process_slot_map');
            }
        }

        $requestedSelect = $spec['select'] ?? [];
        foreach ($requestedSelect as $col) {
            $this->assertNoNonLeakproofJsonb($col, $entityType, 'select');
        }

        $projection = $this->fieldPolicyEnforcer->buildSelectProjection(
            entityType: $entityType,
            requestedColumns: $requestedSelect,
            policy: $policyInput,
            isSmartProcess: $isSmartProcess,
        );

        /** @var list<mixed> $bindings */
        $bindings = $projection['bindings'];
        /** @var list<string> $whereClauses */
        $whereClauses = [];
        /** @var list<string> $orderByClauses */
        $orderByClauses = [];
        /** @var list<string> $groupByClauses */
        $groupByClauses = [];
        /** @var list<string> $havingClauses */
        $havingClauses = [];
        /** @var array<string, ?string> $aggregateExpressions */
        $aggregateExpressions = [];

        // 1. Filters (WHERE) — block Hidden & Masked + ban non-leakproof JSONB
        foreach ($spec['filters'] ?? [] as $filter) {
            $field = trim($filter['field']);
            $this->assertNoNonLeakproofJsonb($field, $entityType, 'filter');
            $this->assertQueryableField($entityType, $field, $normalized, 'filter');

            $op = $this->normalizeOperator($filter['op']);
            $hasValue = array_key_exists('value', $filter);
            $value = $hasValue ? $filter['value'] : null;

            $compiled = $this->compileFilterExpression(
                entityType: $entityType,
                field: $field,
                op: $op,
                value: $value,
                isSmartProcess: $isSmartProcess,
                slotMap: $slotMap,
                eavMap: $eavMap,
            );

            $whereClauses[] = $compiled['sql'];
            foreach ($compiled['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        // 2. Adaptive DepartmentTree predicate (<= 128 ANY(uuid[]) vs > 128 ltree <@)
        $departmentPredicate = null;
        $departmentStrategy = null;
        if ($visibleDeptIds !== null && $visibleDeptIds !== []) {
            $deptPlan = $this->compileDepartmentTreePredicate($visibleDeptIds, $orgScopeLtree);
            $departmentPredicate = $deptPlan['sql'];
            $departmentStrategy = $deptPlan['strategy'];
            $whereClauses[] = $deptPlan['sql'];
            $bindings[] = $deptPlan['binding'];
        }

        // 3. Sorts (ORDER BY) — block Hidden & Masked + ban non-leakproof JSONB
        foreach ($spec['sorts'] ?? [] as $sort) {
            $field = trim($sort['field']);
            $this->assertNoNonLeakproofJsonb($field, $entityType, 'sort');
            $this->assertQueryableField($entityType, $field, $normalized, 'sort');

            $columnSql = $this->resolveDirectLeakproofColumn($entityType, $field, $isSmartProcess, $slotMap, 'sort');
            $direction = strtoupper(trim($sort['direction'] ?? 'ASC'));
            if ($direction !== 'ASC' && $direction !== 'DESC') {
                throw new InvalidArgumentException(sprintf('Invalid sort direction "%s".', $direction));
            }

            $orderByClauses[] = sprintf('%s %s', $columnSql, $direction);
        }

        // 4. GROUP BY — block Hidden & Masked + ban non-leakproof JSONB
        foreach ($spec['group_by'] ?? [] as $groupField) {
            $field = trim($groupField);
            $this->assertNoNonLeakproofJsonb($field, $entityType, 'group_by');
            $this->assertQueryableField($entityType, $field, $normalized, 'group_by');

            $groupByClauses[] = $this->resolveDirectLeakproofColumn($entityType, $field, $isSmartProcess, $slotMap, 'group_by');
        }

        // 5. Aggregates (SUM/AVG/MIN/MAX/COUNT(col)) — block Hidden & Masked
        foreach ($spec['aggregates'] ?? [] as $agg) {
            $alias = trim($agg['alias']);
            $this->assertValidIdentifier($alias, 'aggregate alias');
            $fn = $this->normalizeAggregateFunction($agg['fn']);
            $field = trim($agg['field']);

            if ($field === '*' && $fn === 'COUNT') {
                $aggregateExpressions[$alias] = sprintf('COUNT(*) AS "%s"', $alias);

                continue;
            }

            $this->assertNoNonLeakproofJsonb($field, $entityType, 'aggregate');
            $this->assertQueryableField($entityType, $field, $normalized, 'aggregate');

            $colSql = $this->resolveDirectLeakproofColumn($entityType, $field, $isSmartProcess, $slotMap, 'aggregate');
            $aggregateExpressions[$alias] = sprintf('%s(%s) AS "%s"', $fn, $colSql, $alias);
        }

        // 6. HAVING — block Hidden & Masked + ban non-leakproof JSONB
        foreach ($spec['having'] ?? [] as $having) {
            $fn = $this->normalizeAggregateFunction($having['fn']);
            $field = trim($having['field']);
            $op = $this->normalizeOperator($having['op']);

            if ($field === '*' && $fn === 'COUNT') {
                $expr = 'COUNT(*)';
            } else {
                $this->assertNoNonLeakproofJsonb($field, $entityType, 'having');
                $this->assertQueryableField($entityType, $field, $normalized, 'having');
                $colSql = $this->resolveDirectLeakproofColumn($entityType, $field, $isSmartProcess, $slotMap, 'having');
                $expr = sprintf('%s(%s)', $fn, $colSql);
            }

            [$havingSql, $havingBindings] = $this->buildComparisonSql($expr, $op, $having['value']);
            $havingClauses[] = $havingSql;
            foreach ($havingBindings as $binding) {
                $bindings[] = $binding;
            }
        }

        // 7. Anti-oracle FTS predicate metadata
        $fts = $this->buildAntiOracleFtsPredicate($entityType, $policyInput);
        $ftsPredicate = null;
        if (isset($spec['fts_query']) && trim($spec['fts_query']) !== '') {
            $ftsPredicate = $fts['sql'];
        }

        $hiddenFields = [];
        $maskedFields = [];
        foreach ($normalized as $fieldKey => $rule) {
            if ($rule['mode'] === FieldPolicyMode::Hidden) {
                $hiddenFields[] = $fieldKey;
            } elseif ($rule['mode'] === FieldPolicyMode::Masked) {
                $maskedFields[] = $fieldKey;
            }
        }
        sort($hiddenFields, SORT_STRING);
        sort($maskedFields, SORT_STRING);

        return new CompiledQueryPlan(
            entityType: $entityType,
            selectColumns: $projection['select_expressions'],
            whereClauses: $whereClauses,
            orderByClauses: $orderByClauses,
            groupByClauses: $groupByClauses,
            havingClauses: $havingClauses,
            aggregateExpressions: $aggregateExpressions,
            bindings: $bindings,
            departmentPredicate: $departmentPredicate,
            departmentStrategy: $departmentStrategy,
            ftsPredicate: $ftsPredicate,
            unmaskedReadableFields: $fts['unmasked_readable_fields'],
            hiddenFields: $hiddenFields,
            maskedFields: $maskedFields,
        );
    }

    /**
     * Contour 3: Sanitizes a shared `SavedView` under the viewer's FLS policy BEFORE any `COUNT(*)` runs.
     *
     * - Any filter referencing a `Hidden` or `Masked` field immediately throws `403 access.saved_view_filter_restricted`.
     * - `Hidden` columns are silently dropped (`droppedRestrictedViewColumns++`).
     * - `Masked` columns are retained in the view (displayed masked).
     * - `Hidden`/`Masked` sorts are silently dropped (`droppedRestrictedSorts++`), falling back to `ORDER BY id DESC`.
     *
     * @param SavedViewSpecInput $view
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     */
    #[\NoDiscard]
    public function sanitizeSharedSavedView(
        array $view,
        array|ResolvedFieldPolicy $policy,
    ): SavedViewSanitizationResult {
        $entityType = trim($view['entity_type']);
        if ($entityType === '') {
            throw new InvalidArgumentException('SavedViewSpec entity_type must not be empty.');
        }

        $normalized = $this->fieldPolicyEnforcer->normalizePolicy($policy);

        // 1. Strict anti-oracle check on all view filters BEFORE COUNT(*) or data queries!
        $this->assertSavedViewFiltersAllowed($entityType, $view['filters'] ?? [], $normalized, 0);

        // 2. Display columns: silently drop Hidden, retain Masked (marked masked) & ReadOnly/ReadWrite.
        $columns = [];
        $droppedColumnKeys = [];
        $maskedColumns = [];

        foreach ($view['columns'] ?? [] as $column) {
            $col = trim($column);
            $this->assertNoNonLeakproofJsonb($col, $entityType, 'saved_view.columns');
            $mode = $this->fieldPolicyEnforcer->resolveMode($col, $normalized);

            if ($mode === FieldPolicyMode::Hidden) {
                $droppedColumnKeys[] = $col;

                continue;
            }

            if ($mode === FieldPolicyMode::Masked) {
                $maskedColumns[] = $col;
            }

            $columns[] = $col;
        }

        // 3. Sorts: silently drop Hidden & Masked; fallback to deterministic `ORDER BY id DESC`.
        /** @var list<array{field: string, direction: string}> $sorts */
        $sorts = [];
        $droppedSortKeys = [];

        foreach ($view['sorts'] ?? [] as $sort) {
            $field = trim($sort['field']);
            $this->assertNoNonLeakproofJsonb($field, $entityType, 'saved_view.sorts');
            $mode = $this->fieldPolicyEnforcer->resolveMode($field, $normalized);

            if ($mode->rank() < FieldPolicyMode::ReadOnly->rank()) {
                $droppedSortKeys[] = $field;

                continue;
            }

            $direction = strtoupper(trim($sort['direction'] ?? 'ASC'));
            if ($direction !== 'ASC' && $direction !== 'DESC') {
                throw new InvalidArgumentException(sprintf('Invalid SavedView sort direction "%s".', $direction));
            }

            $sorts[] = [
                'field' => $field,
                'direction' => $direction,
            ];
        }

        $usedFallbackSort = false;
        if ($sorts === []) {
            $sorts = [['field' => 'id', 'direction' => 'DESC']];
            $usedFallbackSort = $droppedSortKeys !== [];
        }

        $orderBySql = $usedFallbackSort
            ? SavedViewSanitizationResult::FALLBACK_ORDER_BY_SQL
            : implode(', ', array_map(
                static fn (array $item): string => sprintf('%s %s', $item['field'], $item['direction']),
                $sorts,
            ));

        return new SavedViewSanitizationResult(
            entityType: $entityType,
            columns: $columns,
            sorts: $sorts,
            orderBySql: $orderBySql,
            droppedRestrictedViewColumns: count($droppedColumnKeys),
            droppedRestrictedSorts: count($droppedSortKeys),
            droppedColumnKeys: $droppedColumnKeys,
            droppedSortKeys: $droppedSortKeys,
            maskedColumns: $maskedColumns,
            usedFallbackSort: $usedFallbackSort,
        );
    }

    /**
     * Contour 3: Builds the parameterized anti-oracle FTS predicate for `access.entity_field_search_index`.
     *
     * Restricts FTS matching strictly to `$unmaskedReadableFields` (`ReadOnly` | `ReadWrite`),
     * ensuring neither `Hidden` nor `Masked` field tokens can ever match a search query.
     *
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $policy
     * @return array{
     *     entity_type: string,
     *     sql: string,
     *     and_sql: string,
     *     pg_array_binding: string,
     *     unmasked_readable_fields: list<string>
     * }
     */
    #[\NoDiscard]
    public function buildAntiOracleFtsPredicate(
        string $entityType,
        array|ResolvedFieldPolicy $policy,
    ): array {
        if (trim($entityType) === '') {
            throw new InvalidArgumentException('Entity type must not be empty.');
        }

        $normalized = $this->fieldPolicyEnforcer->normalizePolicy($policy);
        $unmaskedReadableFields = [];

        foreach ($normalized as $fieldKey => $rule) {
            if ($rule['mode']->rank() >= FieldPolicyMode::ReadOnly->rank()) {
                if (preg_match(self::FIELD_KEY_PATTERN, $fieldKey) !== 1) {
                    throw new InvalidArgumentException(sprintf('Invalid FTS field key "%s".', $fieldKey));
                }
                $unmaskedReadableFields[] = $fieldKey;
            }
        }

        sort($unmaskedReadableFields, SORT_STRING);
        $unmaskedReadableFields = array_values(array_unique($unmaskedReadableFields));

        $pgArrayLiteral = $unmaskedReadableFields === []
            ? '{}'
            : '{'.implode(',', $unmaskedReadableFields).'}';

        return [
            'entity_type' => $entityType,
            'sql' => 'field_key = ANY(?::text[])',
            'and_sql' => 'AND field_key = ANY(?::text[])',
            'pg_array_binding' => $pgArrayLiteral,
            'unmasked_readable_fields' => $unmaskedReadableFields,
        ];
    }

    /**
     * Compiles adaptive `DepartmentTree` scope predicate:
     * - `count($visibleDeptIds) <= 128` -> `department_id = ANY(?::uuid[])`
     * - `count($visibleDeptIds) > 128` -> `dept_path <@ ?::ext.ltree`
     *
     * @param list<string> $visibleDeptIds
     * @return array{sql: string, binding: string, strategy: string}
     */
    #[\NoDiscard]
    public function compileDepartmentTreePredicate(array $visibleDeptIds, ?string $actorOrgLtree): array
    {
        $uniqueIds = [];
        foreach ($visibleDeptIds as $deptId) {
            $trimmed = trim($deptId);
            if (preg_match(self::UUID_PATTERN, $trimmed) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid department UUID "%s".', $deptId));
            }
            $uniqueIds[strtolower($trimmed)] = strtolower($trimmed);
        }

        $canonicalIds = array_values($uniqueIds);
        sort($canonicalIds, SORT_STRING);

        if (count($canonicalIds) <= self::DEPARTMENT_IN_LIST_THRESHOLD) {
            return [
                'sql' => 'department_id = ANY(?::uuid[])',
                'binding' => '{'.implode(',', $canonicalIds).'}',
                'strategy' => CompiledQueryPlan::DEPT_STRATEGY_ANY_UUID_ARRAY,
            ];
        }

        if ($actorOrgLtree === null || preg_match(self::LTREE_PATTERN, $actorOrgLtree) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.org_scope_ltree_missing',
                detail: 'Adaptive DepartmentTree query (> 128 departments) requires a valid actor org_scope_ltree.',
            );
        }

        return [
            'sql' => 'dept_path <@ ?::ext.ltree',
            'binding' => $actorOrgLtree,
            'strategy' => CompiledQueryPlan::DEPT_STRATEGY_LTREE_SUBTREE,
        ];
    }

    /**
     * @param list<array<string, mixed>> $filters
     * @param array<string, NormalizedFlsRule> $normalized
     */
    private function assertSavedViewFiltersAllowed(
        string $entityType,
        array $filters,
        array $normalized,
        int $depth,
    ): void {
        if ($depth > 32) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.saved_view_filter_depth_exceeded',
                detail: 'SavedView filter nesting exceeds maximum allowed depth.',
            );
        }

        foreach ($filters as $node) {
            if (isset($node['items']) && is_array($node['items'])) {
                /** @var list<array<string, mixed>> $children */
                $children = array_values(array_filter($node['items'], static fn (mixed $item): bool => is_array($item)));
                $this->assertSavedViewFiltersAllowed($entityType, $children, $normalized, $depth + 1);

                continue;
            }

            $field = is_string($node['field'] ?? null) ? trim($node['field']) : '';
            if ($field === '') {
                continue;
            }

            $this->assertNoNonLeakproofJsonb($field, $entityType, 'saved_view.filter');
            $mode = $this->fieldPolicyEnforcer->resolveMode($field, $normalized);

            if ($mode->rank() < FieldPolicyMode::ReadOnly->rank()) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.saved_view_filter_restricted',
                    detail: 'Shared SavedView contains a filter on a restricted field and cannot be executed.',
                    context: [
                        'entity_type' => $entityType,
                        'clause' => 'filter',
                    ],
                );
            }
        }
    }

    /**
     * @param AuthzContextInput $authz
     * @return array{0: array<string, FlsFieldRule>|ResolvedFieldPolicy, 1: ?list<string>, 2: ?string}
     */
    private function extractAuthz(string $entityType, AuthzContextToken|array $authz): array
    {
        if ($authz instanceof AuthzContextToken) {
            $policy = $authz->flsPolicyMap[$entityType] ?? [];

            return [$policy, null, $authz->orgScopeLtree];
        }

        if (isset($authz['fls_policy'])) {
            $policy = $authz['fls_policy'];
        } elseif (isset($authz['fls_policy_map'][$entityType])) {
            $policy = $authz['fls_policy_map'][$entityType];
        } else {
            $policy = [];
        }

        $visibleDeptIds = $authz['visible_dept_ids'] ?? null;
        $orgScopeLtree = $authz['org_scope_ltree'] ?? null;

        return [$policy, $visibleDeptIds, $orgScopeLtree];
    }

    /**
     * @param array<string, NormalizedFlsRule> $normalized
     */
    private function assertQueryableField(
        string $entityType,
        string $field,
        array $normalized,
        string $clause,
    ): void {
        $mode = $this->fieldPolicyEnforcer->resolveMode($field, $normalized);
        if ($mode->rank() < FieldPolicyMode::ReadOnly->rank()) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.fls_oracle_blocked',
                detail: sprintf('Clause "%s" on restricted field "%s" is blocked to prevent FLS oracle leakage.', $clause, $field),
                context: [
                    'entity_type' => $entityType,
                    'clause' => $clause,
                    'field' => $field,
                ],
            );
        }
    }

    private function assertNoNonLeakproofJsonb(string $expression, string $entityType, string $clause): void
    {
        if (preg_match(self::NON_LEAKPROOF_JSONB_PATTERN, $expression) === 1) {
            throw $this->leakproofViolation($entityType, $expression, $clause);
        }
    }

    private function leakproofViolation(string $entityType, string $expression, string $clause): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'access.fls_leakproof_violation',
            detail: sprintf('Non-leakproof JSONB query expression "%s" is forbidden in "%s" over FORCE RLS.', $expression, $clause),
            context: [
                'entity_type' => $entityType,
                'clause' => $clause,
            ],
        );
    }

    /**
     * @param array<string, string> $slotMap
     * @param array<string, string> $eavMap
     * @return array{sql: string, bindings: list<mixed>}
     */
    private function compileFilterExpression(
        string $entityType,
        string $field,
        string $op,
        mixed $value,
        bool $isSmartProcess,
        array $slotMap,
        array $eavMap,
    ): array {
        if ($isSmartProcess && !in_array($field, self::SP_NATIVE_SYSTEM_COLUMNS, true)) {
            if (isset($slotMap[$field])) {
                $slotCol = $slotMap[$field];
                if (preg_match(self::SP_LEAKPROOF_SLOT_PATTERN, $slotCol) !== 1) {
                    throw $this->leakproofViolation($entityType, $slotCol, 'filter');
                }
                [$sql, $bindings] = $this->buildComparisonSql(sprintf('"%s"', $slotCol), $op, $value);

                return ['sql' => $sql, 'bindings' => $bindings];
            }

            if (isset($eavMap[$field])) {
                $eavCol = $eavMap[$field];
                if (!in_array($eavCol, self::ALLOWED_EAV_VALUE_COLUMNS, true)) {
                    throw $this->leakproofViolation($entityType, $eavCol, 'filter');
                }
                [$cmpSql, $cmpBindings] = $this->buildComparisonSql('e.'.$eavCol, $op, $value);
                $sql = sprintf(
                    'EXISTS (SELECT 1 FROM smart_process.sp_field_eav_index e WHERE e.entity_id = sp_items.id AND e.field_key = ? AND %s)',
                    $cmpSql,
                );

                return [
                    'sql' => $sql,
                    'bindings' => [$field, ...$cmpBindings],
                ];
            }

            // Never fall back to non-leakproof `custom_fields->>`!
            throw $this->leakproofViolation($entityType, $field, 'filter');
        }

        $colSql = $this->resolveDirectLeakproofColumn($entityType, $field, $isSmartProcess, $slotMap, 'filter');
        [$sql, $bindings] = $this->buildComparisonSql($colSql, $op, $value);

        return ['sql' => $sql, 'bindings' => $bindings];
    }

    /**
     * @param array<string, string> $slotMap
     */
    private function resolveDirectLeakproofColumn(
        string $entityType,
        string $field,
        bool $isSmartProcess,
        array $slotMap,
        string $clause,
    ): string {
        if ($isSmartProcess && !in_array($field, self::SP_NATIVE_SYSTEM_COLUMNS, true)) {
            $slotCol = $slotMap[$field] ?? null;
            if ($slotCol === null || preg_match(self::SP_LEAKPROOF_SLOT_PATTERN, $slotCol) !== 1) {
                throw $this->leakproofViolation($entityType, $field, $clause);
            }

            return sprintf('"%s"', $slotCol);
        }

        $this->assertValidIdentifier($field, $clause.' column');

        return sprintf('"%s"', $field);
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildComparisonSql(string $lhsSql, string $op, mixed $value): array
    {
        if ($op === 'IS NULL') {
            if ($value === false) {
                return [$lhsSql.' IS NOT NULL', []];
            }

            return [$lhsSql.' IS NULL', []];
        }

        if ($op === 'IS NOT NULL') {
            return [$lhsSql.' IS NOT NULL', []];
        }

        if ($op === 'BETWEEN') {
            if (!is_array($value) || !array_is_list($value) || count($value) !== 2) {
                throw new InvalidArgumentException('BETWEEN filter requires a 2-element list [min, max].');
            }

            return [$lhsSql.' BETWEEN ? AND ?', [$value[0], $value[1]]];
        }

        if ($op === 'IN' || $op === 'NOT IN') {
            if (!is_array($value) || !array_is_list($value) || $value === []) {
                throw new InvalidArgumentException(sprintf('%s filter requires a non-empty list of values.', $op));
            }
            $placeholders = implode(', ', array_fill(0, count($value), '?'));

            return [sprintf('%s %s (%s)', $lhsSql, $op, $placeholders), $value];
        }

        return [sprintf('%s %s ?', $lhsSql, $op), [$value]];
    }

    private function normalizeOperator(string $rawOp): string
    {
        $key = strtolower(trim($rawOp));
        if (!isset(self::OPERATOR_MAP[$key])) {
            throw new InvalidArgumentException(sprintf('Unsupported filter operator "%s".', $rawOp));
        }

        return self::OPERATOR_MAP[$key];
    }

    private function normalizeAggregateFunction(string $rawFn): string
    {
        $fn = strtoupper(trim($rawFn));
        if (!in_array($fn, self::ALLOWED_AGGREGATES, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported aggregate function "%s".', $rawFn));
        }

        return $fn;
    }

    private function assertValidIdentifier(string $identifier, string $label): void
    {
        if (preg_match(self::IDENT_PATTERN, $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier for %s: "%s".', $label, $identifier));
        }
    }
}
