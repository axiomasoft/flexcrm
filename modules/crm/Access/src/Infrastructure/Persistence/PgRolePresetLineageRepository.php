<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Access\Domain\Contracts\RolePresetLineageRepository;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * PostgreSQL 19 repository for `access.acc_role_preset_lineage` and preset role grants (`S08`).
 * Uses positional `?` placeholders exclusively.
 *
 * @phpstan-import-type RolePresetLineageRecord from RolePresetLineageRepository
 */
final readonly class PgRolePresetLineageRepository implements RolePresetLineageRepository
{
    /**
     * @param ConnectionInterface|Closure(): ConnectionInterface $database
     */
    public function __construct(
        private ConnectionInterface|Closure $database,
    ) {}

    public function findAllForAccount(string $accountId): array
    {
        $db = $this->connection();
        $rows = $db->select(<<<'SQL'
            SELECT account_id, role_id, preset_key, last_synced_hash, customized_keys, synced_at
              FROM access.acc_role_preset_lineage
             WHERE account_id = ?::uuid
             ORDER BY preset_key
            SQL, [$accountId], false);

        $result = [];
        foreach ($rows as $row) {
            $lineage = $this->hydrateLineage($row);
            $result[$lineage['preset_key']] = $lineage;
        }

        return $result;
    }

    public function findByPresetKey(string $accountId, string $presetKey): ?array
    {
        $db = $this->connection();
        $row = $db->selectOne(<<<'SQL'
            SELECT account_id, role_id, preset_key, last_synced_hash, customized_keys, synced_at
              FROM access.acc_role_preset_lineage
             WHERE account_id = ?::uuid AND preset_key = ?
            SQL, [$accountId, $presetKey], false);

        return $row === null ? null : $this->hydrateLineage($row);
    }

    public function existingRoleGrants(string $roleId): array
    {
        $db = $this->connection();
        $rows = $db->select(<<<'SQL'
            SELECT permission_key, data_scope, field_policy_json, effect
              FROM access.acc_role_permissions
             WHERE role_id = ?::uuid
             ORDER BY permission_key
            SQL, [$roleId], false);

        $grants = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string) ($row->field_policy_json ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
            $grants[(string) $row->permission_key] = [
                'data_scope' => (string) $row->data_scope,
                'field_policy' => is_array($decoded) ? $decoded : [],
                'effect' => (string) $row->effect,
            ];
        }

        return $grants;
    }

    public function upsertRoleAndGrants(
        string $accountId,
        string $presetKey,
        string $roleCode,
        string $roleName,
        string $scopeCeiling,
        int $hierarchyRank,
        ?string $requiredAppSlot,
        array $grantsToApply,
    ): string {
        $db = $this->connection();

        $db->statement(<<<'SQL'
            INSERT INTO access.acc_roles (code, name, is_system, scope_ceiling, hierarchy_rank)
            VALUES (?, ?, true, ?, ?)
            ON CONFLICT (code) WHERE company_id IS NULL AND deleted_at IS NULL DO NOTHING
            SQL, [$roleCode, $roleName, $scopeCeiling, $hierarchyRank]);

        $row = $db->selectOne(<<<'SQL'
            SELECT id, is_system
              FROM access.acc_roles
             WHERE code = ? AND company_id IS NULL AND deleted_at IS NULL
             FOR NO KEY UPDATE
            SQL, [$roleCode], false);

        if ($row === null || $row->is_system !== true) {
            throw new RuntimeException(sprintf('System role code "%s" is missing or occupied by a custom role.', $roleCode));
        }

        $roleId = (string) $row->id;

        $db->statement(<<<'SQL'
            UPDATE access.acc_roles
               SET name = ?, scope_ceiling = ?, hierarchy_rank = ?
             WHERE id = ?::uuid
               AND (name, scope_ceiling, hierarchy_rank) IS DISTINCT FROM (?::varchar, ?::varchar, ?::smallint)
            SQL, [$roleName, $scopeCeiling, $hierarchyRank, $roleId, $roleName, $scopeCeiling, $hierarchyRank]);

        foreach ($grantsToApply as $permissionKey => $grant) {
            $segments = explode('.', $permissionKey);
            $module = array_shift($segments);
            $action = array_pop($segments) ?? $module;
            $entity = implode('.', $segments) ?: $action;
            $fieldPolicyJson = json_encode((object) $grant['field_policy'], JSON_THROW_ON_ERROR);

            $db->statement(<<<'SQL'
                WITH desired AS (
                    SELECT ?::uuid AS role_id, ?::varchar AS permission_key, ?::varchar AS module_key,
                           ?::varchar AS entity_key, ?::varchar AS action, ?::varchar AS data_scope,
                           ?::jsonb AS field_policy_json
                )
                INSERT INTO access.acc_role_permissions
                    (role_id, permission_key, module_key, entity_key, action, data_scope, field_policy_json)
                SELECT d.role_id, d.permission_key, d.module_key, d.entity_key, d.action, d.data_scope, d.field_policy_json
                  FROM desired d
                 WHERE NOT EXISTS (
                     SELECT 1 FROM access.acc_role_permissions p
                      WHERE p.role_id = d.role_id
                        AND p.permission_key = d.permission_key
                        AND (p.module_key, p.entity_key, p.action, p.data_scope, p.field_policy_json, p.effect)
                            IS NOT DISTINCT FROM (d.module_key, d.entity_key, d.action, d.data_scope, d.field_policy_json, 'allow'::text)
                 )
                ON CONFLICT (role_id, permission_key) DO UPDATE SET
                    module_key = EXCLUDED.module_key,
                    entity_key = EXCLUDED.entity_key,
                    action = EXCLUDED.action,
                    effect = 'allow',
                    data_scope = EXCLUDED.data_scope,
                    field_policy_json = EXCLUDED.field_policy_json
                SQL, [$roleId, $permissionKey, $module, $entity, $action, $grant['data_scope'], $fieldPolicyJson]);
        }

        return $roleId;
    }

    public function saveLineage(array $lineage): void
    {
        $db = $this->connection();
        $customizedJson = json_encode(array_values($lineage['customized_keys']), JSON_THROW_ON_ERROR);

        $db->statement(<<<'SQL'
            INSERT INTO access.acc_role_preset_lineage
                (account_id, role_id, preset_key, last_synced_hash, customized_keys, synced_at)
            VALUES (?::uuid, ?::uuid, ?, ?, ?::jsonb, pg_catalog.clock_timestamp())
            ON CONFLICT (account_id, role_id) DO UPDATE SET
                preset_key = EXCLUDED.preset_key,
                last_synced_hash = EXCLUDED.last_synced_hash,
                customized_keys = EXCLUDED.customized_keys,
                synced_at = pg_catalog.clock_timestamp()
            SQL, [
            $lineage['account_id'],
            $lineage['role_id'],
            $lineage['preset_key'],
            $lineage['last_synced_hash'],
            $customizedJson,
        ]);
    }

    /**
     * @return RolePresetLineageRecord
     */
    private function hydrateLineage(object $row): array
    {
        $decoded = json_decode((string) ($row->customized_keys ?? '[]'), true, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $customized */
        $customized = is_array($decoded) ? array_values(array_map(strval(...), $decoded)) : [];

        return [
            'account_id' => (string) $row->account_id,
            'role_id' => (string) $row->role_id,
            'preset_key' => (string) $row->preset_key,
            'last_synced_hash' => (string) $row->last_synced_hash,
            'customized_keys' => $customized,
            'synced_at' => (string) ($row->synced_at ?? ''),
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->database instanceof Closure ? ($this->database)() : $this->database;
    }
}
