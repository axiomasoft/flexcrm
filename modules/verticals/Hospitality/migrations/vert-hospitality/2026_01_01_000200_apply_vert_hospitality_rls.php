<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E9.3 — Applies 4 PERMISSIVE + 4 RESTRICTIVE InitPlan FORCE RLS policies
 * via `RlsPolicyBuilder::applyVerticalPolicies()` to all `vert_hospitality.htl_*` tables
 * and locks down PUBLIC privileges.
 */
return new class extends FlexTenantMigration
{
    /** @var list<string> */
    private const array TABLES = [
        'htl_properties',
        'htl_room_types',
        'htl_rooms',
        'htl_rate_plans',
        'htl_seasonal_rates',
        'htl_reservations',
        'htl_folios',
        'htl_folio_charges',
    ];

    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'vert_hospitality';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            REVOKE ALL ON SCHEMA vert_hospitality FROM PUBLIC;
            GRANT USAGE ON SCHEMA vert_hospitality TO crm_core_runtime, crm_core_worker, crm_core_maintenance, flexcrm_archiver, flexcrm_replicator;
            SQL);

        $builder = new RlsPolicyBuilder($db, 'vert_hospitality');

        foreach (self::TABLES as $table) {
            $db->unprepared(sprintf(
                <<<'SQL'
                DROP POLICY IF EXISTS "p_%1$s_org_sel" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "p_%1$s_org_ins" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "p_%1$s_org_upd" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "p_%1$s_org_del" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "r_%1$s_vert_sel" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "r_%1$s_vert_ins" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "r_%1$s_vert_upd" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "r_%1$s_vert_del" ON vert_hospitality."%1$s";
                SQL,
                $table,
            ));

            $_statements = $builder->applyVerticalPolicies(
                schema: 'vert_hospitality',
                table: $table,
                verticalSlug: 'hospitality',
                runtimeRole: 'crm_core_runtime',
                gucPrefix: 'flexcrm',
                scopeGucNoun: 'company',
                accountFunctionCall: 'access.ctx_account_id()',
                visibleScopesFunctionCall: 'access.ctx_visible_company_ids()',
                execute: true,
            );

            $db->unprepared(sprintf(
                <<<'SQL'
                REVOKE ALL ON TABLE vert_hospitality."%1$s" FROM PUBLIC;
                GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE vert_hospitality."%1$s" TO crm_core_runtime, crm_core_worker;
                GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE vert_hospitality."%1$s" TO crm_core_maintenance;
                GRANT SELECT ON TABLE vert_hospitality."%1$s" TO flexcrm_archiver, flexcrm_replicator;
                SQL,
                $table,
            ));
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            $db->unprepared(sprintf(
                <<<'SQL'
                DROP POLICY IF EXISTS "p_%1$s_org_sel" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "p_%1$s_org_ins" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "p_%1$s_org_upd" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "p_%1$s_org_del" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "r_%1$s_vert_sel" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "r_%1$s_vert_ins" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "r_%1$s_vert_upd" ON vert_hospitality."%1$s";
                DROP POLICY IF EXISTS "r_%1$s_vert_del" ON vert_hospitality."%1$s";
                ALTER TABLE vert_hospitality."%1$s" DISABLE ROW LEVEL SECURITY;
                SQL,
                $table,
            ));
        }
    }
};
