<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E9.2 — Applies 4 PERMISSIVE + 4 RESTRICTIVE InitPlan FORCE RLS policies across all 9
 * `vert_construction.cns_*` tables via `RlsPolicyBuilder::applyVerticalPolicies()`,
 * installs the 402-FZ Art. 29 immutability trigger on `cns_ks2_acts`, and restricts grants.
 */
return new class extends FlexTenantMigration
{
    private const array TABLES = [
        'cns_sites',
        'cns_estimates',
        'cns_estimate_items',
        'cns_work_orders',
        'cns_work_order_progress',
        'cns_ks2_acts',
        'cns_ks2_lines',
        'cns_ks3_certificates',
        'cns_site_contractors',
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
        return 'vert_construction';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        foreach (self::TABLES as $tbl) {
            foreach (['org' => 'p', 'vert' => 'r'] as $scope => $prefix) {
                foreach (['sel', 'ins', 'upd', 'del'] as $command) {
                    $db->statement("DROP POLICY IF EXISTS {$prefix}_{$tbl}_{$scope}_{$command} ON vert_construction.{$tbl}");
                }
            }
            $statements = $rls->applyVerticalPolicies(
                schema: 'vert_construction',
                table: $tbl,
                verticalSlug: 'construction',
                runtimeRole: 'crm_core_runtime',
                gucPrefix: 'flexcrm',
                scopeGucNoun: 'company',
                accountColumn: 'account_id',
                accountFunctionCall: 'access.ctx_account_id()',
                visibleScopesFunctionCall: 'access.ctx_visible_company_ids()',
                execute: false,
            );
            $rls->apply($statements);
        }

        $db->unprepared(<<<'SQL'
            -- 402-FZ Art. 29 immutability guard for accepted_final KS-2 acts
            CREATE OR REPLACE FUNCTION vert_construction.guard_finalized_ks2_immutability()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, vert_construction, pg_temp
            AS $fn$
            BEGIN
                IF OLD.status = 'accepted_final' THEN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'construction.ks2_statutory_hold_delete_forbidden: act % is under 402-FZ retention until %',
                            OLD.id, OLD.statutory_hold_until USING ERRCODE = 'P0001';
                    END IF;
                    IF NEW.status <> OLD.status AND NEW.status <> 'superseded' THEN
                        RAISE EXCEPTION 'construction.ks2_finalized_status_downgrade_forbidden: act % cannot transition from accepted_final to %',
                            OLD.id, NEW.status USING ERRCODE = 'P0001';
                    END IF;
                    IF NEW.statutory_hold_until IS NULL
                       OR (OLD.statutory_hold_until IS NOT NULL AND NEW.statutory_hold_until < OLD.statutory_hold_until) THEN
                        RAISE EXCEPTION 'construction.ks2_statutory_hold_shorten_forbidden: statutory_hold_until on act % cannot be shortened or nulled',
                            OLD.id USING ERRCODE = 'P0001';
                    END IF;
                    IF NEW.total_net_minor <> OLD.total_net_minor
                       OR NEW.total_vat_minor <> OLD.total_vat_minor
                       OR NEW.total_gross_minor <> OLD.total_gross_minor
                       OR NEW.document_jcs_sha256 IS DISTINCT FROM OLD.document_jcs_sha256 THEN
                        RAISE EXCEPTION 'construction.ks2_finalized_immutable: create revision/UKD instead of mutating act %',
                            OLD.id USING ERRCODE = 'P0001';
                    END IF;
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END;
            $fn$;

            REVOKE EXECUTE ON FUNCTION vert_construction.guard_finalized_ks2_immutability() FROM PUBLIC;
            DROP TRIGGER IF EXISTS trg_guard_finalized_ks2_immutability ON vert_construction.cns_ks2_acts;
            CREATE TRIGGER trg_guard_finalized_ks2_immutability
                BEFORE UPDATE OR DELETE ON vert_construction.cns_ks2_acts
                FOR EACH ROW EXECUTE FUNCTION vert_construction.guard_finalized_ks2_immutability();

            REVOKE ALL ON SCHEMA vert_construction FROM PUBLIC;
            GRANT USAGE ON SCHEMA vert_construction TO crm_core_runtime, crm_core_worker;
            GRANT SELECT, UPDATE ON vert_construction.cns_ks2_acts, vert_construction.cns_estimates TO crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_guard_finalized_ks2_immutability ON vert_construction.cns_ks2_acts;
            DROP FUNCTION IF EXISTS vert_construction.guard_finalized_ks2_immutability();
            SQL);
    }
};
