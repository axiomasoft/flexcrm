<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\ValueObjects;

/**
 * Immutable anti-oracle compiled SQL query plan produced by `LeakproofQueryCompiler` (`ADR-N19`, `S08`, `S11`).
 *
 * Every predicate, sort, group-by, having, and aggregate expression in this plan is guaranteed
 * to reference exclusively `ReadOnly`/`ReadWrite` fields and PG 19 leakproof columns (zero `custom_fields->>`).
 */
final readonly class CompiledQueryPlan
{
    public const string DEPT_STRATEGY_ANY_UUID_ARRAY = 'any_uuid_array';
    public const string DEPT_STRATEGY_LTREE_SUBTREE = 'ltree_subtree';

    /**
     * @param string $entityType Canonical entity type key (e.g. `sales.deal`, `sp.claims`).
     * @param list<string> $selectColumns Approved SQL SELECT expressions (`Hidden` excluded; JSONB uses `custom_fields - ?::text[]`).
     * @param list<string> $whereClauses Parameterized leakproof SQL WHERE predicates (positional `?`).
     * @param list<string> $orderByClauses Validated leakproof SQL ORDER BY clauses.
     * @param list<string> $groupByClauses Validated SQL GROUP BY expressions.
     * @param list<string> $havingClauses Parameterized SQL HAVING predicates (positional `?`).
     * @param array<string, ?string> $aggregateExpressions Map of alias => SQL aggregate expression (`null` when suppressed).
     * @param list<mixed> $bindings Ordered positional `?` parameter bindings matching SELECT/WHERE/HAVING clauses.
     * @param ?string $departmentPredicate Adaptive DepartmentTree predicate (`department_id = ANY(?::uuid[])` or `dept_path <@ ?::ext.ltree`).
     * @param ?string $departmentStrategy `any_uuid_array` (`<= 128`) or `ltree_subtree` (`> 128`) or `null`.
     * @param ?string $ftsPredicate Parameterized anti-oracle FTS predicate (`field_key = ANY(?::text[])`).
     * @param list<string> $unmaskedReadableFields Fields with mode `ReadOnly` or `ReadWrite` eligible for FTS.
     * @param list<string> $hiddenFields Hidden field keys excluded from SELECT and queries.
     * @param list<string> $maskedFields Masked field keys excluded from WHERE/ORDER BY/GROUP BY/HAVING/AGG/FTS.
     */
    public function __construct(
        public string $entityType,
        public array $selectColumns,
        public array $whereClauses,
        public array $orderByClauses,
        public array $groupByClauses,
        public array $havingClauses,
        public array $aggregateExpressions,
        public array $bindings,
        public ?string $departmentPredicate = null,
        public ?string $departmentStrategy = null,
        public ?string $ftsPredicate = null,
        public array $unmaskedReadableFields = [],
        public array $hiddenFields = [],
        public array $maskedFields = [],
    ) {}

    #[\NoDiscard]
    public function selectSql(): string
    {
        return implode(', ', $this->selectColumns);
    }

    #[\NoDiscard]
    public function whereSql(): string
    {
        return implode(' AND ', $this->whereClauses);
    }

    #[\NoDiscard]
    public function orderBySql(): string
    {
        return implode(', ', $this->orderByClauses);
    }

    #[\NoDiscard]
    public function groupBySql(): string
    {
        return implode(', ', $this->groupByClauses);
    }

    #[\NoDiscard]
    public function havingSql(): string
    {
        return implode(' AND ', $this->havingClauses);
    }
}
