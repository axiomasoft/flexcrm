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
            CREATE TABLE sales.campaigns (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                name text NOT NULL CHECK (length(btrim(name)) BETWEEN 1 AND 200),
                segment_id uuid NOT NULL,
                segment_version integer NOT NULL CHECK (segment_version > 0),
                owner_id uuid NOT NULL,
                list_id uuid NOT NULL,
                channel text NOT NULL CHECK (channel IN ('email', 'sms', 'messenger', 'voice')),
                purpose text NOT NULL CHECK (purpose ~ '^[a-z][a-z0-9_.-]{1,63}$'),
                template_revision_id uuid,
                scheduled_at timestamptz CHECK (isfinite(scheduled_at)),
                state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'ready', 'archived')),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                FOREIGN KEY (company_id, segment_id, segment_version)
                    REFERENCES sales.segments(company_id, id, rule_version),
                CHECK (state <> 'ready' OR template_revision_id IS NOT NULL)
            );
            CREATE INDEX campaigns_owner_idx
                ON sales.campaigns (company_id, owner_id, state, updated_at DESC, id DESC);

            CREATE TABLE sales.campaign_runs (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                campaign_id uuid NOT NULL,
                segment_id uuid NOT NULL,
                segment_version integer NOT NULL CHECK (segment_version > 0),
                snapshot jsonb NOT NULL CHECK (jsonb_typeof(snapshot) = 'object'),
                snapshot_digest bytea NOT NULL CHECK (octet_length(snapshot_digest) = 32),
                destination_key_version integer NOT NULL CHECK (destination_key_version > 0),
                scheduled_at timestamptz NOT NULL CHECK (isfinite(scheduled_at)),
                state text NOT NULL DEFAULT 'scheduled' CHECK (state IN ('scheduled', 'running', 'paused', 'finished', 'cancelled')),
                operation_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, operation_id),
                FOREIGN KEY (company_id, campaign_id)
                    REFERENCES sales.campaigns(company_id, id),
                FOREIGN KEY (company_id, segment_id, segment_version)
                    REFERENCES sales.segments(company_id, id, rule_version)
            );
            CREATE INDEX campaign_runs_schedule_idx
                ON sales.campaign_runs (company_id, scheduled_at, id)
                WHERE state IN ('scheduled', 'running');
            CREATE INDEX campaign_runs_campaign_idx
                ON sales.campaign_runs (company_id, campaign_id, created_at DESC, id DESC);

            CREATE TABLE sales.campaign_recipients (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                run_id uuid NOT NULL,
                recipient_id uuid NOT NULL,
                destination_key bytea NOT NULL CHECK (octet_length(destination_key) = 32),
                current_delivery_id uuid,
                state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'excluded', 'accepted', 'confirmed', 'failed', 'uncertain')),
                reason text,
                checked_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, run_id, destination_key),
                UNIQUE (company_id, current_delivery_id),
                FOREIGN KEY (company_id, run_id)
                    REFERENCES sales.campaign_runs(company_id, id),
                FOREIGN KEY (company_id, current_delivery_id)
                    REFERENCES sales.marketing_delivery_intents(company_id, delivery_id),
                CHECK (state NOT IN ('accepted', 'confirmed', 'uncertain') OR (current_delivery_id IS NOT NULL AND checked_at IS NOT NULL)),
                CHECK (state <> 'excluded' OR (reason IS NOT NULL AND length(btrim(reason)) > 0)),
                CHECK (reason IS NULL OR reason ~ '^[a-z][a-z0-9_.-]{1,63}$')
            );
            CREATE INDEX campaign_recipients_progress_idx
                ON sales.campaign_recipients (company_id, run_id, state, id);
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;

        foreach (['campaigns', 'campaign_runs', 'campaign_recipients'] as $table) {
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
            'DROP TABLE IF EXISTS sales.campaign_recipients, sales.campaign_runs, sales.campaigns;',
        );
    }
};
