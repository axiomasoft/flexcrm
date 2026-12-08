<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    private const array SITE_TABLES = [
        'cns_sites', 'cns_estimates', 'cns_estimate_items', 'cns_work_orders', 'cns_work_order_progress',
        'cns_ks2_acts', 'cns_ks2_lines', 'cns_ks3_certificates', 'cns_site_contractors',
    ];

    public function cell(): string
    {
        return 'crm';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'vert_construction';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        // The validator checks this immutable revision even when the journal recorded the original one.
        $schema = require __DIR__.'/revisions/v2/2026_01_01_000100_create_vert_construction_schema.php';
        $knownRelations = $schema->installedRelations($db);
        if ($db->scalar(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM meta.list_applied_migrations_v1()
                WHERE seq = 84 AND migration_id = 'vertical:2026_01_01_000200_apply_vert_construction_rls'
                    AND checksum_sha256 = 'aaf94bb0e0d68fd9aa1b34c145fe59137cbc89e7db57b17d228e9d3171d74ded')
            SQL, [], false)) {
            // The original blanket grant has no per-relation provenance. An unknown recipient
            // of that grant must be reviewed by its owner before any privileges are changed.
            $ambiguous = $db->scalar(<<<'SQL'
                SELECT string_agg(c.relname, ', ' ORDER BY c.relname)
                FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'vert_construction' AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
                    AND c.relname <> ALL(CAST(? AS text[]))
                    AND has_table_privilege('crm_core_runtime', c.oid, 'SELECT')
                    AND has_table_privilege('crm_core_runtime', c.oid, 'INSERT')
                    AND has_table_privilege('crm_core_runtime', c.oid, 'UPDATE')
                    AND has_table_privilege('crm_core_runtime', c.oid, 'DELETE')
                SQL, ['{'.implode(',', $knownRelations).'}'], false);
            if ($ambiguous !== null) {
                throw new LogicException('Historical Construction schema-wide grant requires owner review for: '.$ambiguous);
            }
        }

        if (in_array('cns_object_estimates', $knownRelations, true)) {
            $schema->bindObjectGuards($db, true);
        }
        foreach (self::SITE_TABLES as $table) {
            $db->statement("REVOKE ALL PRIVILEGES ON TABLE vert_construction.{$table} FROM crm_core_worker");
        }
        $this->workerPolicies($db, true);
        $db->unprepared(<<<'SQL'
            GRANT SELECT, UPDATE (validation_421pr_status, validation_report_json, validated_at, updated_at)
                ON vert_construction.cns_estimates TO crm_core_worker;
            GRANT SELECT, UPDATE (edo_package_id, signed_xml_file_id, finance_operation_id, updated_at)
                ON vert_construction.cns_ks2_acts TO crm_core_worker;
            REVOKE EXECUTE ON FUNCTION vert_construction.guard_finalized_ks2_immutability() FROM PUBLIC;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->workerPolicies($db, false);
        $db->unprepared(<<<'SQL'
            REVOKE ALL PRIVILEGES ON TABLE vert_construction.cns_estimates, vert_construction.cns_ks2_acts FROM crm_core_worker;
            GRANT SELECT, UPDATE ON TABLE vert_construction.cns_estimates, vert_construction.cns_ks2_acts TO crm_core_worker;
            SQL);
    }

    private function workerPolicies(ConnectionInterface $db, bool $enable): void
    {
        $roles = $enable ? 'crm_core_runtime, crm_core_worker' : 'crm_core_runtime';
        foreach ([
            'cns_estimates' => "status IN ('draft','validating','validation_failed')",
            'cns_ks2_acts' => "status IN ('draft','in_approval','signed_internal','edo_dispatched')",
        ] as $table => $mutable) {
            $relation = 'vert_construction.'.$table;
            $db->statement("ALTER POLICY p_{$table}_org_sel ON {$relation} TO {$roles}");
            $db->statement("ALTER POLICY r_{$table}_vert_sel ON {$relation} TO {$roles}");
            $db->statement("ALTER POLICY p_{$table}_org_upd ON {$relation} TO {$roles}");

            // The unchanged INSERT policy carries the site's canonical write entitlement. Keep
            // the four command-specific restrictive policies and narrow UPDATE only for workers.
            $entitled = $db->scalar(<<<'SQL'
                SELECT pg_get_expr(polwithcheck, polrelid) FROM pg_policy
                WHERE polrelid = CAST(? AS regclass) AND polname = ? AND NOT polpermissive AND polcmd = 'a'
                SQL, [$relation, 'r_'.$table.'_vert_ins'], false);
            if (! is_string($entitled) || $entitled === '') {
                throw new LogicException('Missing Construction site write policy on '.$relation);
            }
            $predicate = $enable ? "({$entitled}) AND ((SELECT current_user) <> 'crm_core_worker' OR ({$mutable}))" : $entitled;
            $db->statement("ALTER POLICY r_{$table}_vert_upd ON {$relation} TO {$roles}
                USING ({$predicate}) WITH CHECK ({$predicate})");
        }
    }
};
