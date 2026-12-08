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
        return 'crm';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            DO $$
            DECLARE
                v_schema text;
                v_old_schema text;
                v_old_name text;
                v_new_schema text;
                v_new_name text;
                v_relid oid;
                v_kind "char";
                v_acl aclitem[];
                v_priv record;
                v_col record;
            BEGIN
                FOREACH v_schema IN ARRAY ARRAY['sales', 'smart_process', 'workflows', 'calendar', 'attendance', 'mod'] LOOP
                    EXECUTE pg_catalog.format('CREATE SCHEMA IF NOT EXISTS %I AUTHORIZATION crm_core_owner', v_schema);
                    EXECUTE pg_catalog.format('REVOKE ALL ON SCHEMA %I FROM PUBLIC', v_schema);
                    EXECUTE pg_catalog.format('GRANT USAGE ON SCHEMA %I TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, flexcrm_archiver, flexcrm_replicator', v_schema);
                    EXECUTE pg_catalog.format('ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA %I GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator', v_schema);
                    EXECUTE pg_catalog.format('ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA %I GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator', v_schema);
                    SET LOCAL ROLE crm_core_migrator;
                    EXECUTE pg_catalog.format('ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA %I GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator', v_schema);
                    EXECUTE pg_catalog.format('ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA %I GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator', v_schema);
                    SET LOCAL ROLE crm_core_owner;
                END LOOP;

                FOR v_old_schema, v_old_name, v_new_schema, v_new_name IN
                    SELECT
                        n.nspname AS old_schema,
                        c.relname AS old_name,
                        CASE
                            WHEN n.nspname = 'org' AND c.relname LIKE 'org\_%' ESCAPE '\' THEN 'org'
                            WHEN n.nspname = 'org' AND c.relname LIKE 'mod\_%' ESCAPE '\' THEN 'mod'
                            WHEN n.nspname = 'access' AND c.relname LIKE 'acc\_%' ESCAPE '\'
                                AND c.relname NOT IN ('acc_app_seat_assignments', 'acc_seat_pool_caps') THEN 'access'
                            WHEN n.nspname = 'crm' THEN 'sales'
                            WHEN n.nspname = 'tasks' AND c.relname IN (
                                'proc_custom_entities', 'proc_field_schemas', 'proc_field_defs',
                                'proc_entity_stages', 'proc_records', 'proc_entity_relations',
                                'proc_record_links', 'proc_entity_links', 'proc_entity_acls',
                                'proc_idx_text', 'proc_idx_num', 'proc_idx_ts', 'proc_idx_uuid',
                                'proc_projections', 'proc_quota_counters'
                            ) THEN 'smart_process'
                            WHEN n.nspname = 'tasks' AND c.relname LIKE 'proc\_%' ESCAPE '\' THEN 'workflows'
                            WHEN n.nspname = 'tasks' AND (c.relname LIKE 'tsk\_%' ESCAPE '\' OR c.relname LIKE 'sys\_%' ESCAPE '\') THEN 'tasks'
                            WHEN n.nspname = 'office_ops' AND c.relname LIKE 'cal\_%' ESCAPE '\' THEN 'calendar'
                            WHEN n.nspname = 'office_ops' AND c.relname LIKE 'att\_%' ESCAPE '\' THEN 'attendance'
                            WHEN n.nspname = 'commerce' AND c.relname LIKE 'tcom\_%' ESCAPE '\' THEN 'commerce'
                            ELSE NULL
                        END AS new_schema,
                        CASE
                            WHEN n.nspname = 'org' AND c.relname LIKE 'org\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            WHEN n.nspname = 'org' AND c.relname = 'mod_modules' THEN 'modules'
                            WHEN n.nspname = 'org' AND c.relname LIKE 'mod\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            WHEN n.nspname = 'access' AND c.relname LIKE 'acc\_%' ESCAPE '\'
                                AND c.relname NOT IN ('acc_app_seat_assignments', 'acc_seat_pool_caps') THEN substr(c.relname, 5)
                            WHEN n.nspname = 'crm' AND c.relname LIKE 'crm\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            WHEN n.nspname = 'crm' THEN c.relname
                            WHEN n.nspname = 'tasks' AND c.relname LIKE 'proc\_%' ESCAPE '\' THEN substr(c.relname, 6)
                            WHEN n.nspname = 'tasks' AND c.relname LIKE 'tsk\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            WHEN n.nspname = 'tasks' AND c.relname LIKE 'sys\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            WHEN n.nspname = 'office_ops' AND c.relname LIKE 'cal\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            WHEN n.nspname = 'office_ops' AND c.relname LIKE 'att\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            WHEN n.nspname = 'commerce' AND c.relname = 'tcom_company_stores' THEN 'company_stores'
                            WHEN n.nspname = 'commerce' AND c.relname = 'tcom_deal_quote_links' THEN 'deal_quote_links'
                            WHEN n.nspname = 'commerce' AND c.relname = 'tcom_order_fx_snapshots' THEN 'order_fx_snapshots'
                            WHEN n.nspname = 'commerce' AND c.relname LIKE 'tcom\_%' ESCAPE '\' THEN substr(c.relname, 6)
                            ELSE NULL
                        END AS new_name
                    FROM pg_catalog.pg_class c
                    JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                    WHERE c.relkind IN ('r', 'p')
                      AND NOT c.relispartition
                      AND n.nspname IN ('org', 'access', 'crm', 'tasks', 'office_ops', 'commerce')
                LOOP
                    IF v_new_schema IS NULL OR v_new_name IS NULL THEN
                        CONTINUE;
                    END IF;
                    IF v_old_schema = v_new_schema AND v_old_name = v_new_name THEN
                        CONTINUE;
                    END IF;
                    IF pg_catalog.to_regclass(pg_catalog.format('%I.%I', v_new_schema, v_new_name)) IS NOT NULL THEN
                        CONTINUE;
                    END IF;

                    SELECT c.oid, c.relkind, c.relacl
                      INTO v_relid, v_kind, v_acl
                      FROM pg_catalog.pg_class c
                      JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                     WHERE n.nspname = v_old_schema AND c.relname = v_old_name;

                    IF v_relid IS NULL OR v_kind NOT IN ('r', 'p') THEN
                        CONTINUE;
                    END IF;

                    IF v_old_schema <> v_new_schema THEN
                        EXECUTE pg_catalog.format('ALTER TABLE %I.%I SET SCHEMA %I', v_old_schema, v_old_name, v_new_schema);
                    END IF;
                    IF v_old_name <> v_new_name THEN
                        EXECUTE pg_catalog.format('ALTER TABLE %I.%I RENAME TO %I', v_new_schema, v_old_name, v_new_name);
                    END IF;
                    EXECUTE pg_catalog.format(
                        'CREATE VIEW %I.%I WITH (security_invoker = true) AS SELECT * FROM %I.%I',
                        v_old_schema, v_old_name, v_new_schema, v_new_name
                    );
                    EXECUTE pg_catalog.format('ALTER VIEW %I.%I OWNER TO crm_core_owner', v_old_schema, v_old_name);
                    EXECUTE pg_catalog.format('REVOKE ALL ON TABLE %I.%I FROM PUBLIC', v_old_schema, v_old_name);

                    IF v_acl IS NOT NULL THEN
                        FOR v_priv IN
                            SELECT r.rolname AS grantee, e.privilege_type
                              FROM pg_catalog.aclexplode(v_acl) e
                              JOIN pg_catalog.pg_roles r ON r.oid = e.grantee
                             WHERE e.grantee <> 0
                               AND r.rolname <> 'crm_core_owner'
                               AND e.privilege_type IN ('SELECT', 'INSERT', 'UPDATE', 'DELETE')
                        LOOP
                            EXECUTE pg_catalog.format(
                                'GRANT %s ON TABLE %I.%I TO %I',
                                v_priv.privilege_type, v_old_schema, v_old_name, v_priv.grantee
                            );
                        END LOOP;
                    END IF;

                    FOR v_col IN
                        SELECT a.attname, r.rolname AS grantee, e.privilege_type
                          FROM pg_catalog.pg_attribute a
                          CROSS JOIN pg_catalog.aclexplode(a.attacl) e
                          JOIN pg_catalog.pg_roles r ON r.oid = e.grantee
                         WHERE a.attrelid = v_relid
                           AND a.attnum > 0
                           AND NOT a.attisdropped
                           AND a.attacl IS NOT NULL
                           AND e.grantee <> 0
                           AND r.rolname <> 'crm_core_owner'
                           AND e.privilege_type IN ('SELECT', 'INSERT', 'UPDATE')
                    LOOP
                        EXECUTE pg_catalog.format(
                            'GRANT %s (%I) ON TABLE %I.%I TO %I',
                            v_col.privilege_type, v_col.attname, v_old_schema, v_old_name, v_col.grantee
                        );
                    END LOOP;

                    EXECUTE pg_catalog.format(
                        'GRANT SELECT ON TABLE %I.%I TO flexcrm_archiver, flexcrm_replicator',
                        v_old_schema, v_old_name
                    );
                END LOOP;

                IF pg_catalog.to_regprocedure('crm.apply_timeline_table_policies(name)') IS NOT NULL THEN
                    EXECUTE replace(
                        pg_catalog.pg_get_functiondef('crm.apply_timeline_table_policies(name)'::regprocedure),
                        'ALTER TABLE crm.%I',
                        'ALTER TABLE sales.%I'
                    );
                END IF;
                IF pg_catalog.to_regprocedure('crm.ensure_timeline_partition(date)') IS NOT NULL THEN
                    EXECUTE replace(
                        replace(
                            replace(
                                pg_catalog.pg_get_functiondef('crm.ensure_timeline_partition(date)'::regprocedure),
                                'ARRAY[''crm_timeline'', ''crm_timeline_targets'']',
                                'ARRAY[''timeline'', ''timeline_targets'']'
                            ),
                            'to_regclass(format(''crm.%I'', v_parent))',
                            'to_regclass(format(''sales.%I'', v_parent))'
                        ),
                        'PARTITION OF crm.%I',
                        'PARTITION OF sales.%I'
                    );
                END IF;
            END $$;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DO $$
            DECLARE
                v_view record;
            BEGIN
                FOR v_view IN
                    SELECT
                        nv.nspname AS old_schema,
                        cv.relname AS old_name,
                        CASE
                            WHEN nv.nspname = 'org' AND cv.relname LIKE 'org\_%' ESCAPE '\' THEN 'org'
                            WHEN nv.nspname = 'org' AND cv.relname LIKE 'mod\_%' ESCAPE '\' THEN 'mod'
                            WHEN nv.nspname = 'access' AND cv.relname LIKE 'acc\_%' ESCAPE '\'
                                AND cv.relname NOT IN ('acc_app_seat_assignments', 'acc_seat_pool_caps') THEN 'access'
                            WHEN nv.nspname = 'crm' THEN 'sales'
                            WHEN nv.nspname = 'tasks' AND cv.relname IN (
                                'proc_custom_entities', 'proc_field_schemas', 'proc_field_defs',
                                'proc_entity_stages', 'proc_records', 'proc_entity_relations',
                                'proc_record_links', 'proc_entity_links', 'proc_entity_acls',
                                'proc_idx_text', 'proc_idx_num', 'proc_idx_ts', 'proc_idx_uuid',
                                'proc_projections', 'proc_quota_counters'
                            ) THEN 'smart_process'
                            WHEN nv.nspname = 'tasks' AND cv.relname LIKE 'proc\_%' ESCAPE '\' THEN 'workflows'
                            WHEN nv.nspname = 'tasks' AND (cv.relname LIKE 'tsk\_%' ESCAPE '\' OR cv.relname LIKE 'sys\_%' ESCAPE '\') THEN 'tasks'
                            WHEN nv.nspname = 'office_ops' AND cv.relname LIKE 'cal\_%' ESCAPE '\' THEN 'calendar'
                            WHEN nv.nspname = 'office_ops' AND cv.relname LIKE 'att\_%' ESCAPE '\' THEN 'attendance'
                            WHEN nv.nspname = 'commerce' AND cv.relname LIKE 'tcom\_%' ESCAPE '\' THEN 'commerce'
                            ELSE NULL
                        END AS new_schema,
                        CASE
                            WHEN nv.nspname = 'org' AND cv.relname LIKE 'org\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'org' AND cv.relname = 'mod_modules' THEN 'modules'
                            WHEN nv.nspname = 'org' AND cv.relname LIKE 'mod\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'access' AND cv.relname LIKE 'acc\_%' ESCAPE '\'
                                AND cv.relname NOT IN ('acc_app_seat_assignments', 'acc_seat_pool_caps') THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'crm' AND cv.relname LIKE 'crm\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'crm' THEN cv.relname
                            WHEN nv.nspname = 'tasks' AND cv.relname LIKE 'proc\_%' ESCAPE '\' THEN substr(cv.relname, 6)
                            WHEN nv.nspname = 'tasks' AND cv.relname LIKE 'tsk\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'tasks' AND cv.relname LIKE 'sys\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'office_ops' AND cv.relname LIKE 'cal\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'office_ops' AND cv.relname LIKE 'att\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'commerce' AND cv.relname = 'tcom_company_stores' THEN 'company_stores'
                            WHEN nv.nspname = 'commerce' AND cv.relname = 'tcom_deal_quote_links' THEN 'deal_quote_links'
                            WHEN nv.nspname = 'commerce' AND cv.relname = 'tcom_order_fx_snapshots' THEN 'order_fx_snapshots'
                            WHEN nv.nspname = 'commerce' AND cv.relname LIKE 'tcom\_%' ESCAPE '\' THEN substr(cv.relname, 6)
                            ELSE NULL
                        END AS new_name
                    FROM pg_catalog.pg_class cv
                    JOIN pg_catalog.pg_namespace nv ON nv.oid = cv.relnamespace
                    WHERE cv.relkind = 'v'
                      AND nv.nspname IN ('org', 'access', 'crm', 'tasks', 'office_ops', 'commerce')
                LOOP
                    IF v_view.new_schema IS NULL OR v_view.new_name IS NULL THEN
                        CONTINUE;
                    END IF;
                    IF pg_catalog.to_regclass(pg_catalog.format('%I.%I', v_view.new_schema, v_view.new_name)) IS NULL THEN
                        CONTINUE;
                    END IF;
                    EXECUTE pg_catalog.format('DROP VIEW IF EXISTS %I.%I', v_view.old_schema, v_view.old_name);
                    IF v_view.new_name <> v_view.old_name THEN
                        EXECUTE pg_catalog.format('ALTER TABLE %I.%I RENAME TO %I', v_view.new_schema, v_view.new_name, v_view.old_name);
                    END IF;
                    IF v_view.old_schema <> v_view.new_schema THEN
                        EXECUTE pg_catalog.format('ALTER TABLE %I.%I SET SCHEMA %I', v_view.new_schema, v_view.old_name, v_view.old_schema);
                    END IF;
                END LOOP;
            END $$;
            SQL);
    }
};
