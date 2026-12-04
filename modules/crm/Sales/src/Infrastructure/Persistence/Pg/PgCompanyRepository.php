<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\CompanyRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `sales.companies` and `sales.counterparty_identifiers`
 * using `INSERT ... ON CONFLICT (...) DO SELECT FOR UPDATE RETURNING *` for XID-safe idempotent upserts.
 */
final readonly class PgCompanyRepository implements CompanyRepository
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(ConnectionInterface|Closure $connection)
    {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function findById(string $companyId, string $id): ?array
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM sales.companies WHERE company_id = ? AND id = ? AND archived_at IS NULL',
            [$companyId, $id],
            false,
        );

        return $row !== null ? (array) $row : null;
    }

    public function findForUpdate(string $companyId, string $id): ?array
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM sales.companies WHERE company_id = ? AND id = ? AND archived_at IS NULL FOR NO KEY UPDATE',
            [$companyId, $id],
            false,
        );

        return $row !== null ? (array) $row : null;
    }

    public function upsertByIdentifier(
        string $accountId,
        string $companyId,
        string $ownerUserId,
        string $normalizedType,
        string $normalizedValue,
        array $attributes,
        OperationContext $ctx,
    ): array {
        $db = ($this->connection)();
        $candidateEntityId = UuidV7::generate();
        $identId = UuidV7::generate();

        $identRow = $db->selectOne(
            <<<'SQL'
            INSERT INTO sales.counterparty_identifiers (
                id, account_id, company_id, entity_kind, entity_id, normalized_type, normalized_value, is_primary
            )
            VALUES (CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), 'company', CAST(? AS uuid), ?, ?, true)
            ON CONFLICT (account_id, entity_kind, normalized_type, normalized_value)
            DO SELECT FOR UPDATE RETURNING *
            SQL,
            [$identId, $accountId, $companyId, $candidateEntityId, $normalizedType, $normalizedValue],
            false,
        );

        $ident = $identRow !== null ? (array) $identRow : [];
        $resolvedId = (string) ($ident['entity_id'] ?? $candidateEntityId);
        $created = $resolvedId === $candidateEntityId;

        if ($created) {
            $inserted = $db->selectOne(
                <<<'SQL'
                INSERT INTO sales.companies (
                    id, company_id, owner_user_id, dept_path, title, inn, kpp, ogrn, custom_fields, version
                )
                VALUES (
                    CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS ext.ltree), ?, ?, ?, ?, CAST(? AS jsonb), 1
                )
                ON CONFLICT (id) DO SELECT FOR UPDATE RETURNING *
                SQL,
                [
                    $resolvedId,
                    $companyId,
                    $ownerUserId,
                    (string) ($attributes['dept_path'] ?? 'root'),
                    (string) ($attributes['title'] ?? 'Company'),
                    $attributes['inn'] ?? null,
                    $attributes['kpp'] ?? null,
                    $attributes['ogrn'] ?? null,
                    json_encode($attributes['custom_fields'] ?? (object) [], JSON_THROW_ON_ERROR),
                ],
                false,
            );

            return [
                'record' => $inserted !== null ? (array) $inserted : ['id' => $resolvedId, 'company_id' => $companyId, 'version' => 1] + $attributes,
                'created' => true,
            ];
        }

        $existing = $this->findForUpdate($companyId, $resolvedId);

        return [
            'record' => $existing ?? ['id' => $resolvedId, 'company_id' => $companyId, 'version' => 1] + $attributes,
            'created' => false,
        ];
    }

    public function saveWithVersion(string $companyId, string $id, int $expectedVersion, array $changes): array
    {
        $db = ($this->connection)();
        $setClauses = [];
        $bindings = [];

        foreach (['title', 'inn', 'kpp', 'ogrn'] as $column) {
            if (array_key_exists($column, $changes)) {
                $setClauses[] = "{$column} = ?";
                $bindings[] = $changes[$column];
            }
        }

        $setClauses[] = 'version = version + 1';
        $setClauses[] = 'updated_at = pg_catalog.clock_timestamp()';
        $bindings[] = $companyId;
        $bindings[] = $id;
        $bindings[] = $expectedVersion;

        $sql = sprintf(
            'UPDATE sales.companies SET %s WHERE company_id = ? AND id = ? AND version = ? RETURNING *',
            implode(', ', $setClauses),
        );

        $updated = $db->selectOne($sql, $bindings, false);
        if ($updated === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'sales.version_conflict',
                detail: 'Company was modified concurrently; reload and retry.',
                context: ['company_record_id' => $id, 'expected_version' => $expectedVersion],
            );
        }

        return (array) $updated;
    }

    public function search(string $companyId, string $query, int $limit = 25, ?string $after = null): array
    {
        $db = ($this->connection)();
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($query)).'%';
        $params = [$companyId, $like, $like];
        $cursorSql = '';
        if ($after !== null && $after !== '') {
            $cursorSql = ' AND id > CAST(? AS uuid)';
            $params[] = $after;
        }
        $params[] = max(1, min(100, $limit));

        $rows = $db->select(
            "SELECT * FROM sales.companies WHERE company_id = ? AND archived_at IS NULL AND (title ILIKE ? OR COALESCE(inn, '') ILIKE ?){$cursorSql} ORDER BY id ASC LIMIT ?",
            $params,
            false,
        );

        return array_map(static fn (object $r): array => (array) $r, $rows);
    }
}
