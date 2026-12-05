<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Sql;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterAstCompiler;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterNode;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SanitizedViewQuery;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Compiles a FLS-sanitized `FilterQuerySpec` AST into strictly parameterized PostgreSQL 19 SQL (`$1, $2, ...`).
 *
 * - Enforces strict operator whitelist (`eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `in`, `contains`, `between`, `is_null`).
 * - Resolves column names strictly via `EntityFieldCatalog` (zero raw column concatenation).
 * - Resolves relative dates (`today`, `this_week`) in `creator_timezone` converted to UTC.
 * - Supports `CASE WHEN <fls>` conditional FLS expressions and keyset `CursorPage` pagination.
 */
final readonly class PgFilterAstCompiler implements FilterAstCompiler
{
    public const array ALLOWED_OPERATORS = [
        'eq',
        'neq',
        'gt',
        'gte',
        'lt',
        'lte',
        'in',
        'contains',
        'between',
        'is_null',
    ];

    private const string TABLE_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\.[a-z_][a-z0-9_]{0,62}\z/';

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private EntityFieldCatalog $catalog,
    ) {}

    /**
     * @param list<string> $companyIds
     */
    public function compile(
        EntityTypeKey $entityType,
        SanitizedViewQuery $sanitized,
        ?CursorPage $page = null,
        ?DateTimeImmutable $clock = null,
        array $companyIds = [],
    ): CompiledFilterQuery {
        $table = $this->catalog->tableFor($entityType);
        if ($table === null || preg_match(self::TABLE_PATTERN, $table) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.unregistered_entity_type',
                detail: sprintf('Entity type "%s" has no registered SavedViews table.', $entityType->value),
                context: ['entity_type' => $entityType->value],
            );
        }

        [$schemaName, $tableName] = explode('.', $table, 2);
        $qualifiedTable = sprintf('"%s"."%s"', $schemaName, $tableName);

        $spec = $sanitized->spec;
        $creatorTz = new DateTimeZone($spec->creatorTimezone);
        $now = ($clock ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone($creatorTz);
        $maskedSet = array_fill_keys($sanitized->maskedFields, true);

        /** @var list<string|int|bool|null> $bindings */
        $bindings = [];

        $selectColumns = ['r."id"'];
        $projectedKeys = ['id'];
        foreach ($spec->displayFields as $fieldKey) {
            $def = $this->requireField($entityType, $fieldKey);
            $colExpr = $this->projectColumn($def, isset($maskedSet[$fieldKey]));
            $selectColumns[] = $colExpr;
            $projectedKeys[] = $def->fieldKey;
        }

        $whereSql = $this->compileNode($entityType, $spec->filter, $creatorTz, $now, $bindings, $maskedSet);

        $orderParts = [];
        /** @var list<array{expr: string, pgType: string, dir: string}> $seekCols */
        $seekCols = [];
        foreach ($spec->sortSpec as $sort) {
            $def = $this->requireField($entityType, $sort->field);
            if (! $def->sortable) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.field_not_sortable',
                    detail: sprintf('Field "%s" is not sortable.', $sort->field),
                );
            }
            $expr = $this->sortExpression($def, isset($maskedSet[$def->fieldKey]));
            $dir = $sort->normalizedDirection();
            $orderParts[] = sprintf('%s %s NULLS LAST', $expr, $dir);
            $seekCols[] = [
                'expr' => $expr,
                'pgType' => $def->pgType,
                'dir' => $dir,
            ];
        }

        $orderParts[] = 'r."id" ASC';
        $seekCols[] = [
            'expr' => 'r."id"',
            'pgType' => 'uuid',
            'dir' => 'ASC',
        ];

        $orderByClause = implode(', ', $orderParts);

        $cursorWhere = $this->compileCursorSeek($page, $seekCols, $bindings);
        $combinedWhere = $cursorWhere !== null
            ? sprintf('(%s) AND (%s)', $whereSql, $cursorWhere)
            : $whereSql;

        $limit = $page !== null ? $page->limit : 50;
        $limitParam = $this->addBinding($bindings, $limit);
        // company_id equality uses the entity index; an unscoped filter seq-scans every company.
        $companyPredicate = $this->compileCompanyPredicate($companyIds, $bindings);
        if ($companyPredicate !== null) {
            $combinedWhere = sprintf('(%s) AND %s', $combinedWhere, $companyPredicate);
        }

        $sql = sprintf(
            'SELECT %s FROM %s r WHERE %s ORDER BY %s LIMIT %s',
            implode(', ', $selectColumns),
            $qualifiedTable,
            $combinedWhere,
            $orderByClause,
            $limitParam,
        );

        return new CompiledFilterQuery(
            sql: $sql,
            whereClause: $combinedWhere,
            orderByClause: $orderByClause,
            bindings: $bindings,
            selectColumns: $projectedKeys,
            maskedFields: $sanitized->maskedFields,
        );
    }

    /**
     * @param list<string|int|bool|null> $bindings
     * @param array<string, true> $maskedSet
     */
    private function compileNode(
        EntityTypeKey $entityType,
        FilterNode $node,
        DateTimeZone $creatorTz,
        DateTimeImmutable $nowInCreatorTz,
        array &$bindings,
        array $maskedSet = [],
    ): string {
        if ($node->isGroup()) {
            if ($node->items === []) {
                return 'TRUE';
            }

            $glue = strtoupper($node->combinator ?? 'and');
            $parts = [];
            foreach ($node->items as $child) {
                $parts[] = $this->compileNode($entityType, $child, $creatorTz, $nowInCreatorTz, $bindings, $maskedSet);
            }

            return '('.implode(' '.$glue.' ', $parts).')';
        }

        $fieldKey = $node->field ?? '';
        $op = strtolower($node->op ?? '');
        if (! in_array($op, self::ALLOWED_OPERATORS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_filter_operator',
                detail: sprintf('Filter operator "%s" is not in the allowed whitelist.', $op),
                context: ['operator' => $op],
            );
        }

        $def = $this->requireField($entityType, $fieldKey);
        if (! $def->filterable) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.field_not_filterable',
                detail: sprintf('Field "%s" is not filterable.', $fieldKey),
            );
        }

        if (isset($maskedSet[$fieldKey]) && $def->conditionalFlsSql === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.fls_masked_field_forbidden',
                detail: sprintf('Filter field "%s" is masked by field-level security policy and cannot be queried.', $fieldKey),
                context: ['field' => $fieldKey, 'clause' => 'filter'],
            );
        }

        $col = sprintf('r."%s"', $def->columnName);
        if ($def->conditionalFlsSql !== null) {
            $col = sprintf('(CASE WHEN %s THEN %s ELSE NULL END)', $def->conditionalFlsSql, $col);
        }

        if ($op === 'is_null') {
            $wantNull = $node->value === null ? true : (bool) $node->value;

            return $wantNull ? "{$col} IS NULL" : "{$col} IS NOT NULL";
        }

        if ($op === 'in') {
            return $this->compileIn($col, $def->pgType, $node->value, $bindings);
        }

        if ($op === 'contains') {
            if (! is_string($node->value)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_filter_value',
                    detail: 'Operator "contains" requires a string value.',
                );
            }
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $node->value);
            $param = $this->addBinding($bindings, '%'.$escaped.'%');

            return sprintf('%s ILIKE %s::text ESCAPE \'\\\'', $col, $param);
        }

        if ($op === 'between') {
            return $this->compileBetween($col, $def, $node->value, $nowInCreatorTz, $bindings);
        }

        if (in_array($def->pgType, ['timestamptz', 'date'], true) && is_string($node->value)) {
            $range = $this->resolveRelativeDateRange($node->value, $nowInCreatorTz);
            if ($range !== null) {
                return $this->compileRelativeDateComparison($col, $def->pgType, $op, $range[0], $range[1], $bindings);
            }
        }

        $sqlOp = match ($op) {
            'eq' => '=',
            'neq' => '<>',
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
        };

        $normalized = $this->normalizeScalar($node->value, $def->pgType);
        $param = $this->addBinding($bindings, $normalized);

        return sprintf('%s %s %s::%s', $col, $sqlOp, $param, $def->pgType);
    }

    /**
     * @param list<string|int|bool|null> $bindings
     */
    private function compileIn(string $col, string $pgType, mixed $value, array &$bindings): string
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 100) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_filter_value',
                detail: 'Operator "in" requires a list of at most 100 values.',
            );
        }

        if ($value === []) {
            return 'FALSE';
        }

        $placeholders = [];
        foreach ($value as $item) {
            $placeholders[] = sprintf('%s::%s', $this->addBinding($bindings, $this->normalizeScalar($item, $pgType)), $pgType);
        }

        return sprintf('%s IN (%s)', $col, implode(', ', $placeholders));
    }

    /**
     * @param list<string|int|bool|null> $bindings
     */
    private function compileBetween(
        string $col,
        EntityFieldDefinition $def,
        mixed $value,
        DateTimeImmutable $nowInCreatorTz,
        array &$bindings,
    ): string {
        if (! is_array($value) || ! array_is_list($value) || count($value) !== 2) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_filter_value',
                detail: 'Operator "between" requires a two-element [from, to] list.',
            );
        }

        [$rawFrom, $rawTo] = $value;
        if (in_array($def->pgType, ['timestamptz', 'date'], true) && is_string($rawFrom) && is_string($rawTo)) {
            $fromRange = $this->resolveRelativeDateRange($rawFrom, $nowInCreatorTz);
            $toRange = $this->resolveRelativeDateRange($rawTo, $nowInCreatorTz);
            $fromVal = $fromRange !== null ? $fromRange[0] : $this->normalizeScalar($rawFrom, $def->pgType);
            $toVal = $toRange !== null ? $toRange[1] : $this->normalizeScalar($rawTo, $def->pgType);
        } else {
            $fromVal = $this->normalizeScalar($rawFrom, $def->pgType);
            $toVal = $this->normalizeScalar($rawTo, $def->pgType);
        }

        $p1 = $this->addBinding($bindings, $fromVal);
        $p2 = $this->addBinding($bindings, $toVal);

        return sprintf('%s BETWEEN %s::%s AND %s::%s', $col, $p1, $def->pgType, $p2, $def->pgType);
    }

    /**
     * @return array{string, string}|null [inclusiveStartUtc, exclusiveEndUtc]
     */
    private function resolveRelativeDateRange(string $token, DateTimeImmutable $nowInCreatorTz): ?array
    {
        $utc = new DateTimeZone('UTC');
        $startOfDay = $nowInCreatorTz->setTime(0, 0, 0);

        return match ($token) {
            'today' => [
                $startOfDay->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
                $startOfDay->modify('+1 day')->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            ],
            'this_week' => (static function () use ($startOfDay, $utc): array {
                $isoDow = (int) $startOfDay->format('N'); // 1 (Mon) .. 7 (Sun)
                $weekStart = $startOfDay->modify('-'.($isoDow - 1).' days');
                $weekEnd = $weekStart->modify('+7 days');

                return [
                    $weekStart->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
                    $weekEnd->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
                ];
            })(),
            default => null,
        };
    }

    /**
     * @param list<string|int|bool|null> $bindings
     */
    private function compileRelativeDateComparison(
        string $col,
        string $pgType,
        string $op,
        string $startUtc,
        string $endUtc,
        array &$bindings,
    ): string {
        return match ($op) {
            'eq' => (function () use ($col, $pgType, $startUtc, $endUtc, &$bindings): string {
                $p1 = $this->addBinding($bindings, $startUtc);
                $p2 = $this->addBinding($bindings, $endUtc);

                return sprintf('(%s >= %s::%s AND %s < %s::%s)', $col, $p1, $pgType, $col, $p2, $pgType);
            })(),
            'neq' => (function () use ($col, $pgType, $startUtc, $endUtc, &$bindings): string {
                $p1 = $this->addBinding($bindings, $startUtc);
                $p2 = $this->addBinding($bindings, $endUtc);

                return sprintf('(%s < %s::%s OR %s >= %s::%s)', $col, $p1, $pgType, $col, $p2, $pgType);
            })(),
            'gte' => sprintf('%s >= %s::%s', $col, $this->addBinding($bindings, $startUtc), $pgType),
            'gt' => sprintf('%s >= %s::%s', $col, $this->addBinding($bindings, $endUtc), $pgType),
            'lt' => sprintf('%s < %s::%s', $col, $this->addBinding($bindings, $startUtc), $pgType),
            'lte' => sprintf('%s < %s::%s', $col, $this->addBinding($bindings, $endUtc), $pgType),
            default => throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_filter_operator',
                detail: sprintf('Unsupported operator "%s" for relative date.', $op),
            ),
        };
    }

    /**
     * @param list<array{expr: string, pgType: string, dir: string}> $seekCols
     * @param list<string|int|bool|null> $bindings
     */
    private function compileCursorSeek(?CursorPage $page, array $seekCols, array &$bindings): ?string
    {
        if ($page === null || $page->afterId === null) {
            return null;
        }

        $expectedSortCount = count($seekCols) - 1;
        if (count($page->sortValues) !== $expectedSortCount) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_cursor_values',
                detail: sprintf('Cursor expected %d sort values, got %d.', $expectedSortCount, count($page->sortValues)),
            );
        }

        $cursorValues = [...$page->sortValues, $page->afterId];
        $branches = [];
        /** @var list<string> $prefixConditions */
        $prefixConditions = [];

        foreach ($seekCols as $idx => $meta) {
            $rawVal = $cursorValues[$idx];
            $expr = $meta['expr'];
            $pgType = $meta['pgType'];
            $cmp = $meta['dir'] === 'ASC' ? '>' : '<';

            if ($rawVal === null) {
                $prefixConditions[] = "{$expr} IS NULL";

                continue;
            }

            $normalized = $this->normalizeScalar($rawVal, $pgType);
            $param = $this->addBinding($bindings, $normalized);
            $step = sprintf('(%s %s %s::%s OR %s IS NULL)', $expr, $cmp, $param, $pgType, $expr);
            $branches[] = '('.implode(' AND ', [...$prefixConditions, $step]).')';

            $eqParam = $this->addBinding($bindings, $normalized);
            $prefixConditions[] = sprintf('%s = %s::%s', $expr, $eqParam, $pgType);
        }

        if ($branches === []) {
            return null;
        }

        return '('.implode(' OR ', $branches).')';
    }

    private function projectColumn(EntityFieldDefinition $def, bool $isMasked): string
    {
        $col = sprintf('r."%s"', $def->columnName);
        if ($def->conditionalFlsSql !== null) {
            return sprintf('CASE WHEN %s THEN %s ELSE NULL END AS "%s"', $def->conditionalFlsSql, $col, $def->fieldKey);
        }
        if ($isMasked) {
            return sprintf("'***'::text AS \"%s\"", $def->fieldKey);
        }

        return $def->fieldKey === $def->columnName ? $col : sprintf('%s AS "%s"', $col, $def->fieldKey);
    }

    private function sortExpression(EntityFieldDefinition $def, bool $isMasked): string
    {
        $col = sprintf('r."%s"', $def->columnName);
        if ($def->conditionalFlsSql !== null) {
            return sprintf('(CASE WHEN %s THEN %s ELSE NULL END)', $def->conditionalFlsSql, $col);
        }
        if ($isMasked) {
            return 'NULL';
        }

        return $col;
    }

    private function requireField(EntityTypeKey $entityType, string $fieldKey): EntityFieldDefinition
    {
        $def = $this->catalog->field($entityType, $fieldKey);
        if ($def === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.unregistered_field',
                detail: sprintf('Field "%s" is not registered for entity "%s".', $fieldKey, $entityType->value),
                context: ['entity_type' => $entityType->value, 'field' => $fieldKey],
            );
        }

        return $def;
    }

    private function normalizeScalar(mixed $value, string $pgType): string|int|bool
    {
        return match ($pgType) {
            'uuid' => (function () use ($value): string {
                if (! is_string($value) || preg_match(self::UUID_PATTERN, $value) !== 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'views.invalid_filter_value',
                        detail: 'Expected a valid UUID value.',
                    );
                }

                return strtolower($value);
            })(),
            'bigint' => (function () use ($value): int {
                if (is_int($value)) {
                    return $value;
                }
                if (is_string($value) && preg_match('/\A-?(?:0|[1-9][0-9]*)\z/', $value) === 1) {
                    return (int) $value;
                }
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_filter_value',
                    detail: 'Expected an integer value.',
                );
            })(),
            'numeric' => (function () use ($value): string {
                if (! is_int($value) && (! is_string($value) || preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $value) !== 1)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'views.invalid_filter_value',
                        detail: 'Expected a numeric decimal string or integer.',
                    );
                }

                return (string) $value;
            })(),
            'boolean' => (function () use ($value): bool {
                if (is_bool($value)) {
                    return $value;
                }
                if ($value === 'true' || $value === 1 || $value === '1') {
                    return true;
                }
                if ($value === 'false' || $value === 0 || $value === '0') {
                    return false;
                }
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_filter_value',
                    detail: 'Expected a boolean value.',
                );
            })(),
            'timestamptz', 'date', 'text' => (function () use ($value): string {
                if (! is_string($value) && ! is_int($value)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'views.invalid_filter_value',
                        detail: 'Expected a scalar string value.',
                    );
                }

                return (string) $value;
            })(),
            default => throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_filter_value',
                detail: sprintf('Unsupported PG type "%s".', $pgType),
            ),
        };
    }

    /**
     * @param list<mixed> $companyIds
     * @param list<string|int|bool|null> $bindings
     */
    private function compileCompanyPredicate(array $companyIds, array &$bindings): ?string
    {
        if ($companyIds === []) {
            return null;
        }

        $ids = [];
        foreach ($companyIds as $companyId) {
            if (! is_string($companyId)) {
                continue;
            }
            $companyId = strtolower(trim($companyId));
            if (preg_match(self::UUID_PATTERN, $companyId) !== 1) {
                continue;
            }
            $ids[$companyId] = true;
        }

        if ($ids === []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.company_context_required',
                detail: 'Executing a saved view requires at least one visible company.',
            );
        }

        $scoped = array_keys($ids);
        if (count($scoped) === 1) {
            return sprintf('r."company_id" = %s::uuid', $this->addBinding($bindings, $scoped[0]));
        }

        return sprintf('r."company_id" = ANY(%s::uuid[])', $this->addBinding($bindings, '{'.implode(',', $scoped).'}'));
    }

    /**
     * @param list<string|int|bool|null> $bindings
     */
    private function addBinding(array &$bindings, string|int|bool|null $value): string
    {
        $bindings[] = $value;

        return '$'.count($bindings);
    }
}
