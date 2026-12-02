<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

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
        return 'access';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        if (!$db->pretending() && ($db->transactionLevel() === 0 || $db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                AND pg_catalog.to_regclass('public.tenant_binding') IS NOT NULL
            SQL, [$db->getDatabaseName()], false) !== true)) {
            throw new RuntimeException('Entity quotas require a PostgreSQL 19 tenant migration transaction.');
        }
        // Golden templates already provision this schema. Standalone tenant bootstraps may still need it.
        $db->unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF pg_catalog.to_regnamespace('access') IS NULL THEN
                    CREATE SCHEMA access AUTHORIZATION crm_core_owner;
                END IF;
            END;
            $$;
            SET LOCAL ROLE crm_core_owner;
            REVOKE ALL ON SCHEMA access FROM PUBLIC;
            GRANT USAGE ON SCHEMA access TO org_tree_reader, crm_core_runtime, crm_core_worker, crm_core_maintenance,
                office_files_runtime, office_files_worker, messenger_runtime, messenger_worker,
                feed_runtime, feed_worker, ai_gateway_runtime, ai_gateway_worker;

            CREATE TABLE access.acc_quota_counters (
                company_id uuid NOT NULL CHECK (company_id <> '00000000-0000-0000-0000-000000000000'::uuid),
                metric_key varchar(64) NOT NULL,
                current_count numeric(38,0) NOT NULL DEFAULT 0 CHECK (current_count >= 0),
                reconciled_at timestamptz,
                last_drift_delta numeric(38,0) NOT NULL DEFAULT 0,
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, metric_key)
            );
            ALTER TABLE access.acc_quota_counters ENABLE ROW LEVEL SECURITY;
            ALTER TABLE access.acc_quota_counters FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON access.acc_quota_counters FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON access.acc_quota_counters TO crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON access.acc_quota_counters TO org_tree_reader;
            GRANT SELECT (company_id, deleted_at) ON org.org_departments TO org_tree_reader;
            GRANT SELECT (id, account_id, payload_json) ON org.org_entitlement_cache TO org_tree_reader;

            CREATE POLICY quota_counter_select ON access.acc_quota_counters
                FOR SELECT TO crm_core_owner, org_tree_reader
                USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
            CREATE POLICY quota_counter_insert ON access.acc_quota_counters
                FOR INSERT TO crm_core_owner, org_tree_reader
                WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
            CREATE POLICY quota_counter_update ON access.acc_quota_counters
                FOR UPDATE TO crm_core_owner, org_tree_reader
                USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
                WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
            CREATE POLICY quota_counter_delete ON access.acc_quota_counters
                FOR DELETE TO crm_core_owner
                USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
            CREATE POLICY quota_department_count ON org.org_departments
                FOR SELECT TO crm_core_owner, org_tree_reader
                USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));

            CREATE FUNCTION access.consume_entity_quota_v1(
                p_operation text, p_metric text, p_delta numeric, p_limit numeric
            ) RETURNS numeric
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_account uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_company uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_visible uuid[] := COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
                v_limit_key text;
                v_cached_limit numeric(38,0);
                v_count numeric(38,0);
                v_next numeric;
            BEGIN
                IF v_account IS NULL OR v_company IS NULL OR NOT (v_company = ANY(v_visible)) THEN
                    RAISE EXCEPTION 'quota_company_scope_denied' USING ERRCODE = '42501';
                END IF;
                IF p_delta IS NULL OR p_delta = 0 OR p_delta <> trunc(p_delta)
                    OR abs(p_delta) >= 1e38::numeric
                    OR (p_limit IS NOT NULL AND (p_limit < 0 OR p_limit <> trunc(p_limit) OR p_limit >= 1e38::numeric)) THEN
                    RAISE EXCEPTION 'quota_invalid_quantity' USING ERRCODE = '22023';
                END IF;

                SELECT mapping.limit_key INTO v_limit_key
                FROM (VALUES
                    ('crm.deals.active', 'crm.deals.max', 'crm.deal.create', 'crm.deal.archive'),
                    ('crm.contacts.active', 'crm.contacts.max', 'crm.contact.create', 'crm.contact.archive'),
                    ('crm.pipelines.active', 'crm.pipelines.max', 'crm.pipeline.create', 'crm.pipeline.archive'),
                    ('org.departments.active', 'org.departments.max', 'org.department.create', 'org.department.delete'),
                    ('tasks.templates.active', 'tasks.templates.max', 'tasks.template.create', 'tasks.template.archive'),
                    ('soc.groups.active', 'soc.groups_max', 'soc.group.create', 'soc.group.archive'),
                    ('calendar.sync_connections.active', 'calendar.max_sync_connections', 'calendar.sync_connection.create', 'calendar.sync_connection.delete'),
                    ('mkg.senders.active', 'mkg.senders_max', 'mkg.sender.create', 'mkg.sender.delete'),
                    ('attendance.work_schedules.active', 'attendance.work_schedules.max', 'attendance.work_schedule.create', 'attendance.work_schedule.archive')
                ) AS mapping(metric, limit_key, increment_op, decrement_op)
                WHERE mapping.metric = p_metric
                    AND p_operation = CASE WHEN p_delta > 0 THEN mapping.increment_op ELSE mapping.decrement_op END;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'quota_operation_metric_denied' USING ERRCODE = '42501';
                END IF;

                IF NOT pg_catalog.pg_try_advisory_xact_lock(
                    pg_catalog.hashtextextended('quota:' || v_company::text || ':' || p_metric, 6051)
                ) THEN
                    RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
                END IF;

                SELECT (payload_json -> 'limits' ->> v_limit_key)::numeric(38,0) INTO v_cached_limit
                FROM org.org_entitlement_cache WHERE id = 1 AND account_id = v_account;

                -- Initialize from existing active departments once for upgraded tenants.
                INSERT INTO access.acc_quota_counters (company_id, metric_key, current_count)
                VALUES (v_company, p_metric,
                    CASE WHEN p_metric = 'org.departments.active' AND NOT EXISTS (
                        SELECT 1 FROM access.acc_quota_counters WHERE company_id = v_company AND metric_key = p_metric
                    ) THEN (
                        SELECT count(*) FROM org.org_departments WHERE company_id = v_company AND deleted_at IS NULL
                    ) ELSE 0 END
                )
                ON CONFLICT (company_id, metric_key) DO SELECT FOR UPDATE
                RETURNING current_count INTO v_count;

                v_next := v_count + p_delta;
                IF v_next < 0 THEN
                    RAISE EXCEPTION 'quota_counter_underflow' USING ERRCODE = '22023';
                END IF;
                IF p_delta > 0 AND v_next > least(p_limit, v_cached_limit) THEN
                    RAISE EXCEPTION 'quota_exceeded' USING ERRCODE = 'P0001';
                END IF;

                UPDATE access.acc_quota_counters
                SET current_count = v_next, updated_at = pg_catalog.clock_timestamp()
                WHERE company_id = v_company AND metric_key = p_metric;
                RETURN v_next;
            END;
            $$;
            REVOKE ALL ON FUNCTION access.consume_entity_quota_v1(text, text, numeric, numeric) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION access.consume_entity_quota_v1(text, text, numeric, numeric) TO
                crm_core_runtime, crm_core_worker, office_files_runtime, office_files_worker,
                messenger_runtime, messenger_worker, feed_runtime, feed_worker, ai_gateway_runtime, ai_gateway_worker;

            CREATE FUNCTION access.reconcile_department_quota_v1() RETURNS numeric
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_company uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_count numeric(38,0);
                v_version timestamptz;
                v_drift numeric(38,0);
            BEGIN
                IF session_user <> 'crm_core_worker' OR v_company IS NULL
                    OR NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '') IS NULL
                    OR NOT (v_company = ANY(COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]
                    ))) THEN
                    RAISE EXCEPTION 'quota_company_scope_denied' USING ERRCODE = '42501';
                END IF;

                SELECT counter.current_count, counter.updated_at, (
                    SELECT count(*) FROM org.org_departments WHERE company_id = v_company AND deleted_at IS NULL
                ) - counter.current_count
                INTO v_count, v_version, v_drift
                FROM access.acc_quota_counters AS counter
                WHERE counter.company_id = v_company AND counter.metric_key = 'org.departments.active';
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;
                IF NOT pg_catalog.pg_try_advisory_xact_lock(
                    pg_catalog.hashtextextended('quota:' || v_company::text || ':org.departments.active', 6051)
                ) THEN
                    RETURN NULL;
                END IF;

                UPDATE access.acc_quota_counters
                SET reconciled_at = pg_catalog.clock_timestamp(), last_drift_delta = v_drift
                WHERE company_id = v_company AND metric_key = 'org.departments.active'
                    AND updated_at = v_version AND current_count = v_count;
                IF FOUND THEN
                    RETURN v_drift;
                END IF;
                RETURN NULL;
            END;
            $$;
            REVOKE ALL ON FUNCTION access.reconcile_department_quota_v1() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION access.reconcile_department_quota_v1() TO crm_core_worker;
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP FUNCTION access.reconcile_department_quota_v1();
            DROP FUNCTION access.consume_entity_quota_v1(text, text, numeric, numeric);
            DROP POLICY quota_department_count ON org.org_departments;
            DROP TABLE access.acc_quota_counters;
            SQL);
    }
};
