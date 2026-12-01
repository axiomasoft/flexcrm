<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Eloquent;

use InvalidArgumentException;

final class ConstructionPolicies
{
    public const TABLES = [
        'cns_objects', 'cns_wbs_nodes', 'cns_intercompany_contracts', 'cns_subcontractor_access',
        'cns_estimates', 'cns_estimate_sections', 'cns_estimate_items', 'cns_estimate_resources',
        'cns_estimate_coefficients', 'cns_change_orders', 'cns_requests', 'cns_request_items',
        'cns_work_orders', 'cns_works', 'cns_ks_acts', 'cns_ks_act_lines', 'cns_external_submissions',
    ];

    public static function forTable(string $table): string
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException('Unknown construction table.');
        }
        $name = 'vert_construction.'.$table;
        $roles = 'crm_core_runtime, crm_core_worker';
        $account = self::setting('account_id', '::uuid').' IS NOT NULL';
        $visible = "company_id = ANY (COALESCE(".self::setting('visible_company_ids', '::uuid[]').", '{}'::uuid[]))";
        $active = 'company_id = '.self::setting('company_id', '::uuid');
        $staff = self::setting('active_role_slug')." IN (
            'company_owner', 'company_admin', 'department_head', 'accountant', 'sales_manager',
            'employee', 'external_auditor', 'ai_agent_service', 'cns_project_director',
            'cns_gc_manager', 'cns_foreman', 'cns_pto_engineer', 'cns_estimator', 'cns_procurement'
        )";
        $read = "{$account} AND {$visible}";
        $write = "{$read} AND {$active}";
        $delete = self::restriction($staff, 'false');
        $select = self::restriction($staff, self::subcontractorScope($table, false));
        $mutate = self::restriction($staff, self::subcontractorScope($table, true));

        return <<<SQL
            ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$name} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON {$name} FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON {$name} TO {$roles}, crm_core_maintenance;
            REVOKE TRUNCATE ON {$name} FROM PUBLIC, {$roles}, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_{$table}_select ON {$name} AS PERMISSIVE FOR SELECT TO {$roles} USING ({$read});
            CREATE POLICY p_{$table}_insert ON {$name} AS PERMISSIVE FOR INSERT TO {$roles} WITH CHECK ({$write});
            CREATE POLICY p_{$table}_update ON {$name} AS PERMISSIVE FOR UPDATE TO {$roles} USING ({$write}) WITH CHECK ({$write});
            CREATE POLICY p_{$table}_delete ON {$name} AS PERMISSIVE FOR DELETE TO {$roles} USING ({$write});
            CREATE POLICY r_{$table}_select ON {$name} AS RESTRICTIVE FOR SELECT TO {$roles} USING ({$select});
            CREATE POLICY r_{$table}_insert ON {$name} AS RESTRICTIVE FOR INSERT TO {$roles} WITH CHECK ({$mutate});
            CREATE POLICY r_{$table}_update ON {$name} AS RESTRICTIVE FOR UPDATE TO {$roles} USING ({$mutate}) WITH CHECK ({$mutate});
            CREATE POLICY r_{$table}_delete ON {$name} AS RESTRICTIVE FOR DELETE TO {$roles} USING ({$delete});
            CREATE POLICY p_{$table}_guard_read ON {$name} FOR SELECT TO crm_core_migrator USING ({$write});
            CREATE POLICY p_{$table}_guard_lock ON {$name} FOR UPDATE TO crm_core_migrator USING ({$write}) WITH CHECK (false);
            SQL;
    }

    private static function setting(string $name, string $cast = ''): string
    {
        return "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.{$name}', true), ''){$cast})";
    }

    private static function restriction(string $staff, string $scope): string
    {
        $role = self::setting('active_role_slug');
        return "({$role} IS NOT NULL AND (({$staff}) OR ({$role} = 'cns_subcontractor_viewer' AND ({$scope}))))";
    }

    private static function subcontractorScope(string $table, bool $write): string
    {
        $actor = self::setting('actor_crm_company_id', '::uuid');
        $active = 'revoked_at IS NULL AND (expires_at IS NULL OR expires_at > pg_catalog.clock_timestamp())';
        $subcontract = "act_direction IN ('subcontract_inbound', 'subcontract_outbound')";
        $assigned = "contractor_crm_company_id = {$actor}";
        $logged = $write ? " AND qc_status = 'logged'" : '';
        $draft = $write ? " AND status IN ('draft', 'in_review')" : '';
        $workGrant = $write ? " AND g.access_scope IN ('work_order_ks6a_log','work_order_ks2_submit')" : '';
        $actGrant = $write ? " AND g.access_scope = 'work_order_ks2_submit'" : '';

        return match ($table) {
            'cns_subcontractor_access' => $write ? 'false' : "{$assigned} AND {$active}",
            'cns_objects' => $write ? 'false' : self::grant($table, 'object_id', 'id'),
            'cns_work_orders' => $write ? 'false' : "{$assigned} AND ".self::grant($table, 'work_order_id', 'id'),
            'cns_works' => "{$assigned}{$logged} AND ".self::grant($table, 'work_order_id', 'work_order_id', $workGrant),
            'cns_ks_acts' => "{$assigned} AND {$subcontract}{$draft} AND ".self::grant($table, 'work_order_id', 'work_order_id', $actGrant),
            'cns_ks_act_lines' => "EXISTS (
                SELECT 1 FROM vert_construction.cns_ks_acts a
                WHERE a.company_id = cns_ks_act_lines.company_id AND a.id = cns_ks_act_lines.ks_act_id
                    AND a.{$assigned} AND a.{$subcontract}".($write ? " AND a.status IN ('draft','in_review')
                    AND ".self::grant('a', 'work_order_id', 'work_order_id', $actGrant) : '').'
            )',
            default => 'false',
        };
    }

    private static function grant(string $table, string $column, string $reference, string $requiredScope = ''): string
    {
        return "EXISTS (SELECT 1 FROM vert_construction.cns_subcontractor_access g
            WHERE g.company_id = {$table}.company_id AND g.{$column} = {$table}.{$reference}
                AND g.contractor_crm_company_id = ".self::setting('actor_crm_company_id', '::uuid')."
                AND g.revoked_at IS NULL AND (g.expires_at IS NULL OR g.expires_at > pg_catalog.clock_timestamp()){$requiredScope})";
    }
}
