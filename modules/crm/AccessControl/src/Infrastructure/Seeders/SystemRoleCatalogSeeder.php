<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Seeders;

use FlexCrm\Modules\AccessControl\Domain\SystemRoleCode;
use Illuminate\Database\Connection;
use Illuminate\Database\Seeder;
use RuntimeException;
use stdClass;

final class SystemRoleCatalogSeeder extends Seeder
{
    public function __construct(private readonly Connection $database) {}

    public function run(): void
    {
        $db = $this->database;
        if ($db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new RuntimeException('System role seeding must own its transaction.');
        }
        $catalog = self::catalog();
        $db->transaction(function () use ($db, $catalog): void {
            $this->initializeSeedContext($db);
            foreach (SystemRoleCode::cases() as $role) {
                $id = $this->seedRole($db, $role, $catalog[$role->value]);
                foreach ($catalog[$role->value] as $key => $permission) {
                    $this->seedPermission($db, $id, $key, $permission);
                }
            }
        });
    }

    /** @return array<string, array<string, array{scope: \FlexCrm\Modules\AccessControl\Domain\DataScope, stages: ?array, fields: array, condition: ?array}>> */
    public static function catalog(): array
    {
        return SystemRoleCatalogDefinition::catalog();
    }

    private function initializeSeedContext(Connection $db): void
    {
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s';");
        if ($db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND current_user IN ('crm_core_maintenance', 'crm_core_migrator')
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
            SQL, [$db->getDatabaseName()], false) !== true || $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM public.tenant_binding AS b WHERE b.singleton
                  AND b.owner_id = 'tenant-postgres' AND b.protocol IN ('tenant.binding/1', 'tenant-postgres/v1')
                  AND b.resource_ref <> '' AND b.incarnation <> '' AND b.recovery_generation <> ''
                  AND pg_catalog.to_jsonb(b) @> ?::jsonb
            )
            SQL, [json_encode($db->getConfig('tenant_binding') ?? new stdClass(), JSON_THROW_ON_ERROR)], false) !== true) {
            throw new RuntimeException('System role seeding requires the configured tenant database and seed role.');
        }
        $db->selectOne(<<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.company_mode', 'system', true),
                   pg_catalog.set_config('flexcrm.allow_system_seed', 'on', true)
            SQL, [], false);
    }

    private function seedRole(Connection $db, SystemRoleCode $code, array $permissions): string
    {
        $name = ucwords(str_replace('_', ' ', $code->value));
        $db->statement(<<<'SQL'
            INSERT INTO access.acc_roles (code, name, is_system, scope_ceiling, hierarchy_rank)
            VALUES (?, ?, true, ?, ?)
            ON CONFLICT (code) WHERE company_id IS NULL AND deleted_at IS NULL DO NOTHING
            SQL, [$code->value, $name, $code->scopeCeiling()->value, $code->hierarchyRank()]);
        $row = $db->selectOne(<<<'SQL'
            SELECT id, is_system FROM access.acc_roles
            WHERE code = ? AND company_id IS NULL AND deleted_at IS NULL FOR NO KEY UPDATE
            SQL, [$code->value], false);
        if ($row === null || $row->is_system !== true) {
            throw new RuntimeException('A shared custom role occupies the system role code '.$code->value.'.');
        }

        $db->table('access.acc_role_permissions')->where('role_id', $row->id)
            ->whereNotIn('permission_key', array_keys($permissions))->delete();
        $db->update(<<<'SQL'
            UPDATE access.acc_roles SET name = ?, scope_ceiling = ?, hierarchy_rank = ?
            WHERE id = ? AND (name, scope_ceiling, hierarchy_rank) IS DISTINCT FROM (?::varchar, ?::varchar, ?::smallint)
            SQL, [$name, $code->scopeCeiling()->value, $code->hierarchyRank(), $row->id,
            $name, $code->scopeCeiling()->value, $code->hierarchyRank()]);

        return $row->id;
    }

    private function seedPermission(Connection $db, string $role, string $key, array $permission): void
    {
        $segments = explode('.', $key);
        $module = array_shift($segments);
        $action = array_pop($segments) ?? $module;
        $entity = implode('.', $segments) ?: $action;
        $json = static fn (?array $value): ?string => $value === null ? null : json_encode((object) $value, JSON_THROW_ON_ERROR);

        // Skip equal rows before the BEFORE INSERT trigger can bump the role revision.
        $db->statement(<<<'SQL'
            WITH desired AS (
                SELECT ?::uuid AS role_id, ?::varchar AS permission_key, ?::varchar AS module_key,
                       ?::varchar AS entity_key, ?::varchar AS action, ?::varchar AS data_scope,
                       ?::jsonb AS stage_scope_json, ?::jsonb AS field_policy_json, ?::jsonb AS condition_json
            )
            INSERT INTO access.acc_role_permissions
                (role_id, permission_key, module_key, entity_key, action, data_scope, stage_scope_json, field_policy_json, condition_json)
            SELECT d.* FROM desired d
            WHERE NOT EXISTS (
                SELECT FROM access.acc_role_permissions p WHERE p.role_id = d.role_id AND p.permission_key = d.permission_key
                  AND (p.module_key, p.entity_key, p.action, p.data_scope, p.stage_scope_json, p.field_policy_json, p.condition_json, p.effect)
                  IS NOT DISTINCT FROM (d.module_key, d.entity_key, d.action, d.data_scope, d.stage_scope_json, d.field_policy_json, d.condition_json, 'allow'::text)
            )
            ON CONFLICT (role_id, permission_key) DO UPDATE SET
                module_key = EXCLUDED.module_key, entity_key = EXCLUDED.entity_key, action = EXCLUDED.action,
                effect = 'allow', data_scope = EXCLUDED.data_scope, stage_scope_json = EXCLUDED.stage_scope_json,
                field_policy_json = EXCLUDED.field_policy_json, condition_json = EXCLUDED.condition_json
            SQL, [$role, $key, $module, $entity, $action, $permission['scope']->value,
            $json($permission['stages']), $json($permission['fields']), $json($permission['condition'])]);
    }
}
