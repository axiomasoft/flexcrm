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
        return 'sales';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE sales.segments (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                name text NOT NULL CHECK (length(btrim(name)) BETWEEN 1 AND 200),
                owner_id uuid NOT NULL,
                mode text NOT NULL CHECK (mode IN ('rules', 'static')),
                rules jsonb,
                rule_version integer NOT NULL DEFAULT 1 CHECK (rule_version > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id, rule_version),
                CHECK ((mode = 'rules') = (rules IS NOT NULL)),
                CHECK (rules IS NULL OR jsonb_typeof(rules) = 'object')
            );
            CREATE INDEX segments_owner_idx
                ON sales.segments (company_id, owner_id, created_at DESC, id DESC)
                WHERE archived_at IS NULL;

            CREATE TABLE sales.segment_members (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                segment_id uuid NOT NULL,
                rule_version integer NOT NULL CHECK (rule_version > 0),
                recipient_id uuid NOT NULL,
                added_by uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, segment_id, rule_version, recipient_id),
                FOREIGN KEY (company_id, segment_id, rule_version)
                    REFERENCES sales.segments(company_id, id, rule_version),
                FOREIGN KEY (company_id, recipient_id)
                    REFERENCES sales.contacts(company_id, id)
            );
            CREATE INDEX segment_members_recipient_idx
                ON sales.segment_members (company_id, recipient_id, segment_id, rule_version);

            CREATE TABLE sales.consent_evidence (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                recipient_id uuid NOT NULL,
                destination_key bytea NOT NULL CHECK (octet_length(destination_key) = 32),
                destination_key_version integer NOT NULL CHECK (destination_key_version > 0),
                list_id uuid NOT NULL,
                channel text NOT NULL CHECK (channel IN ('email', 'sms', 'messenger', 'voice')),
                purpose text NOT NULL CHECK (purpose ~ '^[a-z][a-z0-9_.-]{1,63}$'),
                policy_version text NOT NULL CHECK (length(policy_version) BETWEEN 1 AND 96),
                evidence_ref uuid NOT NULL,
                action text NOT NULL CHECK (action IN ('grant', 'revoke')),
                revision bigint NOT NULL CHECK (revision > 0),
                effective_at timestamptz NOT NULL,
                operation_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, operation_id),
                UNIQUE (company_id, recipient_id, list_id, channel, purpose, destination_key_version, destination_key, revision),
                FOREIGN KEY (company_id, recipient_id, list_id)
                    REFERENCES sales.marketing_consents(company_id, recipient_id, list_id)
            );
            CREATE INDEX consent_evidence_lookup_idx
                ON sales.consent_evidence (company_id, recipient_id, list_id, channel, purpose, revision DESC);
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;

        foreach (['segments', 'segment_members', 'consent_evidence'] as $table) {
            $rls->forTable($table)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->allowDelete(false)
                ->withCustomPredicates(
                    select: $scope,
                    insert: $scope,
                    updateUsing: $scope,
                    updateCheck: $scope,
                    delete: $scope,
                )
                ->applyToTable();

            $db->unprepared("GRANT SELECT ON TABLE sales.{$table} TO flexcrm_archiver, flexcrm_replicator;");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(
            'DROP TABLE IF EXISTS sales.consent_evidence, sales.segment_members, sales.segments;',
        );
    }
};
