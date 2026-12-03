<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `access.acc_roles` and `access.acc_role_permissions` (`ADR-N18`, `S08`).
 * Uses positional `?` placeholders exclusively.
 *
 * @phpstan-import-type RoleRecord from RoleRepository
 * @phpstan-import-type RolePermissionRecord from RoleRepository
 */
final readonly class PgRoleRepository implements RoleRepository
{
    /**
     * @param ConnectionInterface|Closure(): ConnectionInterface $database
     */
    public function __construct(
        private ConnectionInterface|Closure $database,
    ) {}

    public function findById(string $accountId, string $roleId): ?array
    {
        $row = $this->connection()->selectOne(<<<'SQL'
            SELECT account_id, id, slug, name, archetype, required_app_slot,
                   is_system, is_archived, version, created_at, updated_at
              FROM access.acc_roles
             WHERE account_id = ?::uuid AND id = ?::uuid
            SQL, [$accountId, $roleId], false);

        return $row === null ? null : $this->hydrateRole($row);
    }

    public function findBySlug(string $accountId, string $slug): ?array
    {
        $row = $this->connection()->selectOne(<<<'SQL'
            SELECT account_id, id, slug, name, archetype, required_app_slot,
                   is_system, is_archived, version, created_at, updated_at
              FROM access.acc_roles
             WHERE account_id = ?::uuid AND slug = ?
            SQL, [$accountId, $slug], false);

        return $row === null ? null : $this->hydrateRole($row);
    }

    public function findAllForAccount(string $accountId, bool $includeArchived = false): array
    {
        $sql = $includeArchived
            ? <<<'SQL'
                SELECT account_id, id, slug, name, archetype, required_app_slot,
                       is_system, is_archived, version, created_at, updated_at
                  FROM access.acc_roles
                 WHERE account_id = ?::uuid
                 ORDER BY slug
                SQL
            : <<<'SQL'
                SELECT account_id, id, slug, name, archetype, required_app_slot,
                       is_system, is_archived, version, created_at, updated_at
                  FROM access.acc_roles
                 WHERE account_id = ?::uuid AND is_archived = false
                 ORDER BY slug
                SQL;

        $rows = $this->connection()->select($sql, [$accountId], false);

        return array_values(array_map($this->hydrateRole(...), $rows));
    }

    public function permissionsForRole(string $accountId, string $roleId): array
    {
        $rows = $this->connection()->select(<<<'SQL'
            SELECT account_id, role_id, permission_key, data_scope,
                   fls_overrides, allowed_stage_ids, abac_caveat
              FROM access.acc_role_permissions
             WHERE account_id = ?::uuid AND role_id = ?::uuid
             ORDER BY permission_key
            SQL, [$accountId, $roleId], false);

        $permissions = [];
        foreach ($rows as $row) {
            $record = $this->hydratePermission($row);
            $permissions[$record['permission_key']] = $record;
        }

        return $permissions;
    }

    public function saveRole(array $role): void
    {
        $this->connection()->statement(<<<'SQL'
            INSERT INTO access.acc_roles (
                account_id, id, slug, name, archetype, required_app_slot,
                is_system, is_archived, version, created_at, updated_at
            ) VALUES (
                ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?,
                COALESCE(NULLIF(?, '')::timestamptz, pg_catalog.clock_timestamp()),
                pg_catalog.clock_timestamp()
            )
            ON CONFLICT (account_id, id) DO UPDATE SET
                slug = EXCLUDED.slug,
                name = EXCLUDED.name,
                archetype = EXCLUDED.archetype,
                required_app_slot = EXCLUDED.required_app_slot,
                is_archived = EXCLUDED.is_archived,
                version = access.acc_roles.version + 1,
                updated_at = pg_catalog.clock_timestamp()
            SQL, [
            $role['account_id'],
            $role['id'],
            $role['slug'],
            $role['name'],
            $role['archetype'],
            $role['required_app_slot'],
            $role['is_system'],
            $role['is_archived'],
            $role['version'],
            $role['created_at'],
        ]);
    }

    public function replacePermissions(string $accountId, string $roleId, array $permissions): void
    {
        $db = $this->connection();

        $desiredKeys = array_values(array_map(
            static fn (array $item): string => $item['permission_key'],
            $permissions,
        ));

        if ($desiredKeys === []) {
            $db->statement(<<<'SQL'
                DELETE FROM access.acc_role_permissions
                 WHERE account_id = ?::uuid AND role_id = ?::uuid
                SQL, [$accountId, $roleId]);
        } else {
            $placeholders = implode(', ', array_fill(0, count($desiredKeys), '?'));
            $db->statement(sprintf(
                'DELETE FROM access.acc_role_permissions
                  WHERE account_id = ?::uuid AND role_id = ?::uuid
                    AND permission_key NOT IN (%s)',
                $placeholders,
            ), [$accountId, $roleId, ...$desiredKeys]);
        }

        foreach ($permissions as $permission) {
            $flsJson = json_encode((object) $permission['fls_overrides'], JSON_THROW_ON_ERROR);
            $caveatJson = $permission['abac_caveat'] === null
                ? null
                : json_encode($permission['abac_caveat'], JSON_THROW_ON_ERROR);
            $stagesLiteral = self::encodeUuidArray($permission['allowed_stage_ids']);

            $db->statement(<<<'SQL'
                INSERT INTO access.acc_role_permissions (
                    account_id, role_id, permission_key, data_scope,
                    fls_overrides, allowed_stage_ids, abac_caveat
                ) VALUES (?::uuid, ?::uuid, ?, ?, ?::jsonb, ?::uuid[], ?::jsonb)
                ON CONFLICT (account_id, role_id, permission_key) DO UPDATE SET
                    data_scope = EXCLUDED.data_scope,
                    fls_overrides = EXCLUDED.fls_overrides,
                    allowed_stage_ids = EXCLUDED.allowed_stage_ids,
                    abac_caveat = EXCLUDED.abac_caveat
                SQL, [
                $accountId,
                $roleId,
                $permission['permission_key'],
                $permission['data_scope'],
                $flsJson,
                $stagesLiteral,
                $caveatJson,
            ]);
        }
    }

    public function archiveRole(string $accountId, string $roleId): void
    {
        $this->connection()->statement(<<<'SQL'
            UPDATE access.acc_roles
               SET is_archived = true,
                   version = version + 1,
                   updated_at = pg_catalog.clock_timestamp()
             WHERE account_id = ?::uuid AND id = ?::uuid AND is_system = false
            SQL, [$accountId, $roleId]);
    }

    /**
     * @return RoleRecord
     */
    private function hydrateRole(object $row): array
    {
        return [
            'account_id' => (string) $row->account_id,
            'id' => (string) $row->id,
            'slug' => (string) $row->slug,
            'name' => (string) $row->name,
            'archetype' => $row->archetype === null ? null : (string) $row->archetype,
            'required_app_slot' => $row->required_app_slot === null ? null : (string) $row->required_app_slot,
            'is_system' => (bool) $row->is_system,
            'is_archived' => (bool) $row->is_archived,
            'version' => (int) $row->version,
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    /**
     * @return RolePermissionRecord
     */
    private function hydratePermission(object $row): array
    {
        $flsDecoded = json_decode((string) ($row->fls_overrides ?? '{}'), true, 16, JSON_THROW_ON_ERROR);
        $caveatDecoded = $row->abac_caveat === null
            ? null
            : json_decode((string) $row->abac_caveat, true, 16, JSON_THROW_ON_ERROR);

        return [
            'account_id' => (string) $row->account_id,
            'role_id' => (string) $row->role_id,
            'permission_key' => (string) $row->permission_key,
            'data_scope' => (string) $row->data_scope,
            'fls_overrides' => is_array($flsDecoded) ? $flsDecoded : [],
            'allowed_stage_ids' => self::decodePgArray($row->allowed_stage_ids ?? null),
            'abac_caveat' => is_array($caveatDecoded) ? $caveatDecoded : null,
        ];
    }

    /**
     * @param ?list<string> $uuids
     */
    private static function encodeUuidArray(?array $uuids): ?string
    {
        if ($uuids === null) {
            return null;
        }
        if ($uuids === []) {
            return '{}';
        }

        return '{'.implode(',', array_values($uuids)).'}';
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
            static fn (string $part): string => trim($part, '"'),
            explode(',', $inner),
        ));
    }

    private function connection(): ConnectionInterface
    {
        return $this->database instanceof Closure ? ($this->database)() : $this->database;
    }
}
