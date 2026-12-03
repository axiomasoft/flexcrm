<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `access.acc_role_assignments` and `access.acc_entity_shares` (`ADR-N18`, `S08`).
 * Uses positional `?` placeholders exclusively.
 *
 * @phpstan-import-type RoleAssignmentRecord from RoleAssignmentRepository
 * @phpstan-import-type EntityShareRecord from RoleAssignmentRepository
 */
final readonly class PgRoleAssignmentRepository implements RoleAssignmentRepository
{
    /**
     * @param ConnectionInterface|Closure(): ConnectionInterface $database
     */
    public function __construct(
        private ConnectionInterface|Closure $database,
    ) {}

    public function findById(string $accountId, string $assignmentId): ?array
    {
        $row = $this->connection()->selectOne(<<<'SQL'
            SELECT account_id, id, user_id, role_id, scope_kind, scope_company_id,
                   scope_ltree::text AS scope_ltree, resource_ref, allowed_stage_ids,
                   is_active, created_at, updated_at
              FROM access.acc_role_assignments
             WHERE account_id = ?::uuid AND id = ?::uuid
            SQL, [$accountId, $assignmentId], false);

        return $row === null ? null : $this->hydrateAssignment($row);
    }

    public function findActiveForUser(string $accountId, string $userId): array
    {
        $rows = $this->connection()->select(<<<'SQL'
            SELECT account_id, id, user_id, role_id, scope_kind, scope_company_id,
                   scope_ltree::text AS scope_ltree, resource_ref, allowed_stage_ids,
                   is_active, created_at, updated_at
              FROM access.acc_role_assignments
             WHERE account_id = ?::uuid AND user_id = ?::uuid AND is_active = true
             ORDER BY created_at, id
            SQL, [$accountId, $userId], false);

        return array_values(array_map($this->hydrateAssignment(...), $rows));
    }

    public function findActiveForUserAndRole(string $accountId, string $userId, string $roleId): array
    {
        $rows = $this->connection()->select(<<<'SQL'
            SELECT account_id, id, user_id, role_id, scope_kind, scope_company_id,
                   scope_ltree::text AS scope_ltree, resource_ref, allowed_stage_ids,
                   is_active, created_at, updated_at
              FROM access.acc_role_assignments
             WHERE account_id = ?::uuid AND user_id = ?::uuid AND role_id = ?::uuid AND is_active = true
             ORDER BY created_at, id
            SQL, [$accountId, $userId, $roleId], false);

        return array_values(array_map($this->hydrateAssignment(...), $rows));
    }

    public function findActiveSharesForSubject(
        string $accountId,
        string $companyId,
        string $userId,
        array $departmentPaths = [],
        array $projectGroupIds = [],
    ): array {
        $conditions = ['(grantee_kind = ? AND grantee_id = ?)'];
        $bindings = [$accountId, $companyId, 'user', $userId];

        if ($departmentPaths !== []) {
            $bindings[] = 'dept_subtree';
            $deptClauses = [];
            foreach ($departmentPaths as $path) {
                $deptClauses[] = '?::ext.ltree <@ grantee_id::ext.ltree';
                $bindings[] = $path;
            }
            $conditions[] = sprintf('(grantee_kind = ? AND (%s))', implode(' OR ', $deptClauses));
        }

        if ($projectGroupIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($projectGroupIds), '?'));
            $conditions[] = sprintf('(grantee_kind = ? AND grantee_id IN (%s))', $placeholders);
            $bindings[] = 'project_group';
            array_push($bindings, ...array_values($projectGroupIds));
        }

        $sql = sprintf(
            'SELECT account_id, id, company_id, resource_ref, grantee_kind, grantee_id,
                    permission_keys, expires_at, created_by
               FROM access.acc_entity_shares
              WHERE account_id = ?::uuid
                AND company_id = ?::uuid
                AND (expires_at IS NULL OR expires_at > pg_catalog.clock_timestamp())
                AND (%s)
              ORDER BY id',
            implode(' OR ', $conditions),
        );

        $rows = $this->connection()->select($sql, $bindings, false);

        return array_values(array_map($this->hydrateShare(...), $rows));
    }

    public function saveAssignment(array $assignment): void
    {
        $this->connection()->statement(<<<'SQL'
            INSERT INTO access.acc_role_assignments (
                account_id, id, user_id, role_id, scope_kind, scope_company_id,
                scope_ltree, resource_ref, allowed_stage_ids, is_active, created_at, updated_at
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid,
                ?::ext.ltree, ?, ?::uuid[], ?,
                COALESCE(NULLIF(?, '')::timestamptz, pg_catalog.clock_timestamp()),
                pg_catalog.clock_timestamp()
            )
            ON CONFLICT (account_id, id) DO UPDATE SET
                role_id = EXCLUDED.role_id,
                scope_kind = EXCLUDED.scope_kind,
                scope_company_id = EXCLUDED.scope_company_id,
                scope_ltree = EXCLUDED.scope_ltree,
                resource_ref = EXCLUDED.resource_ref,
                allowed_stage_ids = EXCLUDED.allowed_stage_ids,
                is_active = EXCLUDED.is_active,
                updated_at = pg_catalog.clock_timestamp()
            SQL, [
            $assignment['account_id'],
            $assignment['id'],
            $assignment['user_id'],
            $assignment['role_id'],
            $assignment['scope_kind'],
            $assignment['scope_company_id'],
            $assignment['scope_ltree'],
            $assignment['resource_ref'],
            self::encodeTextArray($assignment['allowed_stage_ids']),
            $assignment['is_active'],
            $assignment['created_at'],
        ]);
    }

    public function deactivateAssignment(string $accountId, string $assignmentId): void
    {
        $this->connection()->statement(<<<'SQL'
            UPDATE access.acc_role_assignments
               SET is_active = false,
                   updated_at = pg_catalog.clock_timestamp()
             WHERE account_id = ?::uuid AND id = ?::uuid
            SQL, [$accountId, $assignmentId]);
    }

    public function saveEntityShare(array $share): void
    {
        $this->connection()->statement(<<<'SQL'
            INSERT INTO access.acc_entity_shares (
                account_id, id, company_id, resource_ref, grantee_kind,
                grantee_id, permission_keys, expires_at, created_by
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::text[], ?::timestamptz, ?::uuid
            )
            ON CONFLICT (account_id, id) DO UPDATE SET
                permission_keys = EXCLUDED.permission_keys,
                expires_at = EXCLUDED.expires_at
            SQL, [
            $share['account_id'],
            $share['id'],
            $share['company_id'],
            $share['resource_ref'],
            $share['grantee_kind'],
            $share['grantee_id'],
            self::encodeTextArray($share['permission_keys']),
            $share['expires_at'],
            $share['created_by'],
        ]);
    }

    public function revokeEntityShare(string $accountId, string $shareId): void
    {
        $this->connection()->statement(<<<'SQL'
            DELETE FROM access.acc_entity_shares
             WHERE account_id = ?::uuid AND id = ?::uuid
            SQL, [$accountId, $shareId]);
    }

    public function countActiveOwnershipHolders(string $accountId): int
    {
        $row = $this->connection()->selectOne(<<<'SQL'
            SELECT pg_catalog.count(DISTINCT a.user_id) AS owner_count
              FROM access.acc_role_assignments a
              JOIN access.acc_role_permissions p
                ON p.role_id = a.role_id
               AND (p.account_id IS NULL OR p.account_id = a.account_id)
             WHERE a.account_id = ?::uuid
               AND a.is_active = true
               AND a.scope_kind = 'account'
               AND p.permission_key = 'org.account.manage_ownership'
            SQL, [$accountId], false);

        return $row === null ? 0 : (int) ($row->owner_count ?? 0);
    }

    /**
     * @return RoleAssignmentRecord
     */
    private function hydrateAssignment(object $row): array
    {
        return [
            'account_id' => (string) $row->account_id,
            'id' => (string) $row->id,
            'user_id' => (string) $row->user_id,
            'role_id' => (string) $row->role_id,
            'scope_kind' => (string) $row->scope_kind,
            'scope_company_id' => $row->scope_company_id === null ? null : (string) $row->scope_company_id,
            'scope_ltree' => $row->scope_ltree === null ? null : (string) $row->scope_ltree,
            'resource_ref' => $row->resource_ref === null ? null : (string) $row->resource_ref,
            'allowed_stage_ids' => self::decodePgArray($row->allowed_stage_ids ?? null),
            'is_active' => (bool) $row->is_active,
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    /**
     * @return EntityShareRecord
     */
    private function hydrateShare(object $row): array
    {
        return [
            'account_id' => (string) $row->account_id,
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'resource_ref' => (string) $row->resource_ref,
            'grantee_kind' => (string) $row->grantee_kind,
            'grantee_id' => (string) $row->grantee_id,
            'permission_keys' => self::decodePgArray($row->permission_keys ?? null) ?? [],
            'expires_at' => $row->expires_at === null ? null : (string) $row->expires_at,
            'created_by' => (string) $row->created_by,
        ];
    }

    /**
     * @param ?list<string> $values
     */
    private static function encodeTextArray(?array $values): ?string
    {
        if ($values === null) {
            return null;
        }
        if ($values === []) {
            return '{}';
        }

        $escaped = array_map(
            static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"',
            array_values($values),
        );

        return '{'.implode(',', $escaped).'}';
    }

    /**
     * @return ?list<string>
     */
    private static function decodePgArray(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            return array_values(array_map(strval(...), $value));
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '{}' || $trimmed === '') {
            return [];
        }
        $inner = trim($trimmed, '{}');
        if ($inner === '') {
            return [];
        }

        return array_values(array_map(
            static fn (string $part): string => stripslashes(trim($part, '"')),
            explode(',', $inner),
        ));
    }

    private function connection(): ConnectionInterface
    {
        return $this->database instanceof Closure ? ($this->database)() : $this->database;
    }
}
