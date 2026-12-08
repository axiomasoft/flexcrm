<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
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
        return 'settings';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS settings AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA settings FROM PUBLIC;
            GRANT USAGE ON SCHEMA settings
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA settings
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA settings
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_migrator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA settings
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA settings
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_owner;

            CREATE TABLE IF NOT EXISTS settings.setting_definitions (
                setting_key text PRIMARY KEY,
                owner_module text NOT NULL,
                json_schema jsonb NOT NULL,
                allowed_scopes text[] NOT NULL,
                is_secret boolean NOT NULL DEFAULT false,
                default_value jsonb NOT NULL,
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE IF NOT EXISTS settings.setting_overrides (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NULL,
                company_id uuid NULL,
                setting_key text NOT NULL,
                scope_level text NOT NULL CHECK (scope_level IN ('system', 'plan_app', 'account', 'company', 'department', 'active_role', 'user')),
                scope_ref_id uuid NULL,
                dept_path ext.ltree NULL,
                value_json jsonb NOT NULL,
                locked_by_parent boolean NOT NULL DEFAULT false,
                version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                updated_by uuid NOT NULL,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT chk_setting_overrides_account_presence CHECK (
                    (scope_level = 'system' AND account_id IS NULL)
                    OR (scope_level <> 'system' AND account_id IS NOT NULL)
                ),
                CONSTRAINT chk_setting_overrides_company_presence CHECK (
                    (scope_level IN ('system', 'plan_app', 'account') AND company_id IS NULL)
                    OR (scope_level IN ('company', 'department', 'active_role', 'user') AND company_id IS NOT NULL)
                ),
                CONSTRAINT chk_setting_overrides_dept_path_presence CHECK (
                    (scope_level = 'department' AND dept_path IS NOT NULL)
                    OR (scope_level <> 'department' AND dept_path IS NULL)
                )
            );

            CREATE UNIQUE INDEX IF NOT EXISTS uq_setting_overrides_scope
                ON settings.setting_overrides (account_id, company_id, setting_key, scope_level, scope_ref_id, dept_path)
                NULLS NOT DISTINCT;

            CREATE INDEX IF NOT EXISTS idx_setting_overrides_dept_path_gist
                ON settings.setting_overrides USING gist (dept_path)
                WHERE dept_path IS NOT NULL;

            CREATE TABLE IF NOT EXISTS settings.encrypted_secret_values (
                override_id uuid PRIMARY KEY,
                account_id uuid NOT NULL,
                company_id uuid NULL,
                setting_key text NOT NULL,
                scope_level text NOT NULL CHECK (scope_level IN ('system', 'plan_app', 'account', 'company', 'department', 'active_role', 'user')),
                ciphertext bytea NOT NULL,
                nonce bytea NOT NULL CHECK (pg_catalog.octet_length(nonce) = 24),
                key_version integer NOT NULL CHECK (key_version >= 1),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            SQL);

        $accountBoundExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $activeCompanyExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $visibleCompaniesExpr = <<<'SQL'
            (SELECT COALESCE(
                CASE
                    WHEN pg_catalog.left(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), 1) = '{'
                        THEN NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), '')::uuid[]
                    ELSE pg_catalog.string_to_array(NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), ''), ',')::uuid[]
                END,
                ARRAY[]::uuid[]
            ))
            SQL;

        $definitionsBoundPredicate = sprintf('(%s IS NOT NULL)', $accountBoundExpr);

        $rls->forTable('setting_definitions')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $definitionsBoundPredicate,
                insert: $definitionsBoundPredicate,
                updateUsing: $definitionsBoundPredicate,
                updateCheck: $definitionsBoundPredicate,
                delete: $definitionsBoundPredicate,
            )
            ->applyToTable();

        $overridesSelectPredicate = sprintf(
            '(%s IS NOT NULL AND (("scope_level" = \'system\' AND "account_id" IS NULL) OR ("scope_level" <> \'system\' AND "account_id" = %s)) AND ("scope_level" <> \'account\' OR "scope_ref_id" = %s) AND ("company_id" IS NULL OR "company_id" = %s OR "company_id" = ANY(%s::uuid[])))',
            $accountBoundExpr,
            $accountBoundExpr,
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
        );

        $overridesWritePredicate = sprintf(
            '(%s IS NOT NULL AND "account_id" = %s AND "scope_level" <> \'system\' AND ("scope_level" <> \'account\' OR "scope_ref_id" = %s) AND (("scope_level" IN (\'plan_app\', \'account\') AND "company_id" IS NULL) OR ("scope_level" IN (\'company\', \'department\', \'active_role\', \'user\') AND "company_id" = %s)))',
            $accountBoundExpr,
            $accountBoundExpr,
            $accountBoundExpr,
            $activeCompanyExpr,
        );

        $rls->forTable('setting_overrides')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $overridesSelectPredicate,
                insert: $overridesWritePredicate,
                updateUsing: $overridesWritePredicate,
                updateCheck: $overridesWritePredicate,
                delete: $overridesWritePredicate,
            )
            ->applyToTable();

        $secretsSelectPredicate = sprintf(
            '("account_id" = %s AND ("company_id" IS NULL OR "company_id" = %s OR "company_id" = ANY(%s::uuid[])))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
        );

        $secretsWritePredicate = sprintf(
            '("account_id" = %s AND ("company_id" IS NULL OR "company_id" = %s))',
            $accountBoundExpr,
            $activeCompanyExpr,
        );

        $rls->forTable('encrypted_secret_values')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $secretsSelectPredicate,
                insert: $secretsWritePredicate,
                updateUsing: $secretsWritePredicate,
                updateCheck: $secretsWritePredicate,
                delete: $secretsWritePredicate,
            )
            ->applyToTable();
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS settings.encrypted_secret_values;
            DROP TABLE IF EXISTS settings.setting_overrides;
            DROP TABLE IF EXISTS settings.setting_definitions;
            DROP SCHEMA IF EXISTS settings;
            SQL);
    }
};
