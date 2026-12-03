<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldIndexRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * Leakproof PostgreSQL 19 sidecar repository for:
 * - `smart_process.custom_field_index_entries` (typed B-tree / GiST indexes under FORCE RLS)
 * - `smart_process.custom_field_unique_values` (SHA-256 `norm_hash` uniqueness enforcement)
 * - `smart_process.custom_field_entity_refs`   (polymorphic reverse reference index)
 *
 * Guarantees ZERO `(custom_fields->>...)` JSONB casts in WHERE or ORDER BY.
 */
final readonly class PgCustomFieldIndexRepository implements CustomFieldIndexRepository
{
    /** @var array<string, string> */
    private const array TYPED_COLUMNS = [
        'val_text' => 'val_text',
        'val_num' => 'val_num',
        'val_decimal' => 'val_decimal',
        'val_ts' => 'val_ts',
        'val_range' => 'val_range',
        'val_uuid' => 'val_uuid',
        'val_bool' => 'val_bool',
    ];

    /** @var array<string, string> */
    private const array COLUMN_CASTS = [
        'val_text' => '?::text',
        'val_num' => '?::bigint',
        'val_decimal' => '?::numeric(24,6)',
        'val_ts' => '?::timestamptz',
        'val_range' => '?::tstzrange',
        'val_uuid' => '?::uuid',
        'val_bool' => '?::boolean',
    ];

    /** @var array<string, string> */
    private const array OPERATOR_SQL = [
        'eq' => '=',
        'neq' => '<>',
        'gt' => '>',
        'gte' => '>=',
        'lt' => '<',
        'lte' => '<=',
        'overlaps' => '&&',
    ];

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function replaceEntriesForEntity(
        string $companyId,
        string $entityTypeKey,
        string $entityId,
        array $entries,
    ): void {
        $conn = $this->connection();
        $conn->delete(
            'DELETE FROM smart_process.custom_field_index_entries
             WHERE company_id = ?::uuid AND entity_type_key = ? AND entity_id = ?::uuid',
            [$companyId, $entityTypeKey, $entityId],
        );

        foreach ($entries as $entry) {
            $conn->insert(
                'INSERT INTO smart_process.custom_field_index_entries
                    (id, company_id, entity_type_key, entity_id, field_uid, array_ord,
                     val_text, val_num, val_decimal, currency_code, val_ts, val_range, val_uuid, val_bool)
                 VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?, ?, ?::numeric(24,6), ?, ?::timestamptz, ?::tstzrange, ?::uuid, ?)',
                [
                    UuidV7::generate(),
                    $companyId,
                    $entityTypeKey,
                    $entityId,
                    $entry['field_uid'],
                    $entry['array_ord'],
                    $entry['val_text'],
                    $entry['val_num'],
                    $entry['val_decimal'],
                    $entry['currency_code'],
                    $entry['val_ts'],
                    $entry['val_range'],
                    $entry['val_uuid'],
                    $entry['val_bool'],
                ],
            );
        }
    }

    public function replaceUniqueValuesForEntity(
        string $companyId,
        string $entityTypeKey,
        string $entityId,
        array $uniqueValues,
    ): void {
        $conn = $this->connection();
        $conn->delete(
            'DELETE FROM smart_process.custom_field_unique_values
             WHERE company_id = ?::uuid AND entity_type_key = ? AND entity_id = ?::uuid',
            [$companyId, $entityTypeKey, $entityId],
        );

        foreach ($uniqueValues as $uv) {
            try {
                $conn->insert(
                    'INSERT INTO smart_process.custom_field_unique_values
                        (company_id, entity_type_key, field_uid, norm_hash, entity_id)
                     VALUES (?::uuid, ?, ?, pg_catalog.decode(?, \'hex\'), ?::uuid)',
                    [$companyId, $entityTypeKey, $uv['field_uid'], $uv['norm_hash_hex'], $entityId],
                );
            } catch (QueryException|PDOException $e) {
                if (self::isUniqueViolation($e)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'smart_process.unique_field_violation',
                        detail: sprintf(
                            'Unique constraint violation on custom field "%s" of "%s".',
                            $uv['field_uid'],
                            $entityTypeKey,
                        ),
                        context: ['field_uid' => $uv['field_uid'], 'entity_type_key' => $entityTypeKey],
                        previous: $e,
                    );
                }

                throw $e;
            }
        }
    }

    public function replaceEntityRefsForEntity(
        string $companyId,
        string $sourceEntityType,
        string $sourceEntityId,
        array $refs,
    ): void {
        $conn = $this->connection();
        $conn->delete(
            'DELETE FROM smart_process.custom_field_entity_refs
             WHERE company_id = ?::uuid AND source_entity_type = ? AND source_entity_id = ?::uuid',
            [$companyId, $sourceEntityType, $sourceEntityId],
        );

        foreach ($refs as $ref) {
            $conn->insert(
                'INSERT INTO smart_process.custom_field_entity_refs
                    (id, company_id, source_entity_type, source_entity_id, field_uid, target_entity_type, target_entity_id)
                 VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?::uuid)
                 ON CONFLICT (company_id, source_entity_type, source_entity_id, field_uid, target_entity_type, target_entity_id) DO NOTHING',
                [
                    UuidV7::generate(),
                    $companyId,
                    $sourceEntityType,
                    $sourceEntityId,
                    $ref['field_uid'],
                    $ref['target_entity_type'],
                    $ref['target_entity_id'],
                ],
            );
        }
    }

    public function purgeForEntity(string $companyId, string $entityTypeKey, string $entityId): void
    {
        $conn = $this->connection();
        $conn->delete(
            'DELETE FROM smart_process.custom_field_index_entries
             WHERE company_id = ?::uuid AND entity_type_key = ? AND entity_id = ?::uuid',
            [$companyId, $entityTypeKey, $entityId],
        );
        $conn->delete(
            'DELETE FROM smart_process.custom_field_unique_values
             WHERE company_id = ?::uuid AND entity_type_key = ? AND entity_id = ?::uuid',
            [$companyId, $entityTypeKey, $entityId],
        );
        $conn->delete(
            'DELETE FROM smart_process.custom_field_entity_refs
             WHERE company_id = ?::uuid AND source_entity_type = ? AND source_entity_id = ?::uuid',
            [$companyId, $entityTypeKey, $entityId],
        );
    }

    public function searchEntityIds(
        string $companyId,
        string $entityTypeKey,
        array $filters,
        ?array $sort,
        int $limit,
        int $offset = 0,
    ): array {
        $conn = $this->connection();
        $bindings = [];

        if ($filters === [] && $sort === null) {
            $rows = $conn->select(
                'SELECT DISTINCT entity_id::text AS entity_id
                 FROM smart_process.custom_field_index_entries
                 WHERE company_id = ?::uuid AND entity_type_key = ?
                 ORDER BY entity_id ASC
                 LIMIT ? OFFSET ?',
                [$companyId, $entityTypeKey, $limit, $offset],
                false,
            );

            $ids = [];
            foreach ($rows as $row) {
                if (is_object($row)) {
                    $ids[] = (string) $row->entity_id;
                }
            }

            $countRow = $conn->selectOne(
                'SELECT COUNT(DISTINCT entity_id)::bigint AS total
                 FROM smart_process.custom_field_index_entries
                 WHERE company_id = ?::uuid AND entity_type_key = ?',
                [$companyId, $entityTypeKey],
                false,
            );
            $total = (is_object($countRow) && property_exists($countRow, 'total'))
                ? (int) $countRow->total
                : count($ids);

            return ['ids' => $ids, 'total' => $total];
        }

        // Build leakproof EXISTS predicates strictly over typed columns of custom_field_index_entries
        $firstFilter = $filters[0] ?? null;
        $baseAlias = 'e0';

        $whereParts = [];
        if ($firstFilter !== null) {
            [$col, $opSql, $cast] = self::resolveTypedPredicate($firstFilter['column'], $firstFilter['operator']);
            $whereParts[] = "{$baseAlias}.company_id = ?::uuid";
            $bindings[] = $companyId;
            $whereParts[] = "{$baseAlias}.entity_type_key = ?";
            $bindings[] = $entityTypeKey;
            $whereParts[] = "{$baseAlias}.field_uid = ?";
            $bindings[] = $firstFilter['field_uid'];
            $whereParts[] = "{$baseAlias}.{$col} IS NOT NULL";
            $whereParts[] = "{$baseAlias}.{$col} {$opSql} {$cast}";
            $bindings[] = $firstFilter['value'];

            if (isset($firstFilter['currency_code']) && is_string($firstFilter['currency_code'])) {
                $whereParts[] = "{$baseAlias}.currency_code = ?";
                $bindings[] = $firstFilter['currency_code'];
            }

            foreach (array_slice($filters, 1) as $idx => $filter) {
                $alias = 'ef'.($idx + 1);
                [$fCol, $fOpSql, $fCast] = self::resolveTypedPredicate($filter['column'], $filter['operator']);
                $sub = "EXISTS (SELECT 1 FROM smart_process.custom_field_index_entries AS {$alias}
                    WHERE {$alias}.company_id = ?::uuid
                      AND {$alias}.entity_type_key = ?
                      AND {$alias}.field_uid = ?
                      AND {$alias}.entity_id = {$baseAlias}.entity_id
                      AND {$alias}.{$fCol} IS NOT NULL
                      AND {$alias}.{$fCol} {$fOpSql} {$fCast}";
                $bindings[] = $companyId;
                $bindings[] = $entityTypeKey;
                $bindings[] = $filter['field_uid'];
                $bindings[] = $filter['value'];
                if (isset($filter['currency_code']) && is_string($filter['currency_code'])) {
                    $sub .= " AND {$alias}.currency_code = ?";
                    $bindings[] = $filter['currency_code'];
                }
                $sub .= ')';
                $whereParts[] = $sub;
            }
        } else {
            // Sort-only query: anchor directly on the sorted field's typed partial index
            $whereParts[] = "{$baseAlias}.company_id = ?::uuid";
            $bindings[] = $companyId;
            $whereParts[] = "{$baseAlias}.entity_type_key = ?";
            $bindings[] = $entityTypeKey;
            if ($sort !== null) {
                $sortCol = self::resolveTypedColumn($sort['column']);
                $whereParts[] = "{$baseAlias}.field_uid = ?";
                $bindings[] = $sort['field_uid'];
                $whereParts[] = "{$baseAlias}.{$sortCol} IS NOT NULL";
                $whereParts[] = "{$baseAlias}.array_ord = 0";
            }
        }

        $whereSql = implode(' AND ', $whereParts);
        $countBindings = $bindings;

        $joinSql = '';
        $groupBySql = "GROUP BY {$baseAlias}.entity_id";
        $orderBySql = "ORDER BY {$baseAlias}.entity_id ASC";
        if ($sort !== null) {
            $sortCol = self::resolveTypedColumn($sort['column']);
            $dir = strtolower($sort['direction']) === 'desc' ? 'DESC' : 'ASC';
            if ($firstFilter !== null) {
                $joinSql = "LEFT JOIN smart_process.custom_field_index_entries AS es
                    ON es.company_id = ?::uuid
                   AND es.entity_type_key = ?
                   AND es.field_uid = ?
                   AND es.entity_id = {$baseAlias}.entity_id
                   AND es.array_ord = 0";
                array_unshift($bindings, $companyId, $entityTypeKey, $sort['field_uid']);
                $groupBySql = "GROUP BY {$baseAlias}.entity_id, es.{$sortCol}";
                $orderBySql = "ORDER BY es.{$sortCol} {$dir} NULLS LAST, {$baseAlias}.entity_id ASC";
            } else {
                $groupBySql = "GROUP BY {$baseAlias}.entity_id, {$baseAlias}.{$sortCol}";
                $orderBySql = "ORDER BY {$baseAlias}.{$sortCol} {$dir}, {$baseAlias}.entity_id ASC";
            }
        }

        $sql = "SELECT {$baseAlias}.entity_id::text AS entity_id
                FROM smart_process.custom_field_index_entries AS {$baseAlias}
                {$joinSql}
                WHERE {$whereSql}
                {$groupBySql}
                {$orderBySql}
                LIMIT ? OFFSET ?";
        $bindings[] = $limit;
        $bindings[] = $offset;

        $rows = $conn->select($sql, $bindings, false);
        $ids = [];
        $seen = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $eid = (string) $row->entity_id;
                if (! isset($seen[$eid])) {
                    $seen[$eid] = true;
                    $ids[] = $eid;
                }
            }
        }

        $countSql = "SELECT COUNT(DISTINCT {$baseAlias}.entity_id)::bigint AS total
                     FROM smart_process.custom_field_index_entries AS {$baseAlias}
                     WHERE {$whereSql}";
        $countRow = $conn->selectOne($countSql, $countBindings, false);
        $total = (is_object($countRow) && property_exists($countRow, 'total'))
            ? (int) $countRow->total
            : count($ids);

        return ['ids' => $ids, 'total' => $total];
    }

    public function findSourceEntityRefsByTarget(
        string $companyId,
        string $targetEntityType,
        string $targetEntityId,
        ?string $fieldUid = null,
    ): array {
        $sql = 'SELECT source_entity_type, source_entity_id::text AS source_entity_id, field_uid
                FROM smart_process.custom_field_entity_refs
                WHERE company_id = ?::uuid AND target_entity_type = ? AND target_entity_id = ?::uuid';
        $bindings = [$companyId, $targetEntityType, $targetEntityId];
        if ($fieldUid !== null) {
            $sql .= ' AND field_uid = ?';
            $bindings[] = $fieldUid;
        }
        $sql .= ' ORDER BY source_entity_type ASC, source_entity_id ASC';

        $rows = $this->connection()->select($sql, $bindings, false);
        $refs = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $refs[] = [
                    'source_entity_type' => (string) $row->source_entity_type,
                    'source_entity_id' => (string) $row->source_entity_id,
                    'field_uid' => (string) $row->field_uid,
                ];
            }
        }

        return $refs;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function resolveTypedPredicate(string $column, string $operator): array
    {
        $safeCol = self::resolveTypedColumn($column);
        $safeOp = self::OPERATOR_SQL[$operator] ?? throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'smart_process.invalid_filter_operator',
            detail: sprintf('Unsupported leakproof filter operator "%s".', $operator),
        );

        if ($operator === 'overlaps' && $safeCol !== 'val_range') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_filter_operator',
                detail: 'Operator "overlaps" is only valid on date_range (val_range) fields.',
            );
        }

        return [$safeCol, $safeOp, self::COLUMN_CASTS[$safeCol]];
    }

    private static function resolveTypedColumn(string $column): string
    {
        return self::TYPED_COLUMNS[$column] ?? throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'smart_process.invalid_index_column',
            detail: sprintf('Unknown sidecar index column "%s".', $column),
        );
    }

    private static function isUniqueViolation(QueryException|PDOException $e): bool
    {
        if ((string) $e->getCode() === '23505') {
            return true;
        }

        $prev = $e->getPrevious();
        if ($prev instanceof PDOException && (string) $prev->getCode() === '23505') {
            return true;
        }

        return str_contains($e->getMessage(), '23505')
            || str_contains(strtolower($e->getMessage()), 'unique violation');
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
