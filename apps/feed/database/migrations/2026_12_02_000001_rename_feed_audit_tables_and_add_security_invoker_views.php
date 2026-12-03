<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'feed';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'feed_owner';
    }

    protected function targetSchema(): string
    {
        return 'feed';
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
                v_old_schema text;
                v_old_name text;
                v_new_name text;
                v_relid oid;
                v_kind "char";
                v_acl aclitem[];
                v_priv record;
                v_col record;
            BEGIN
                FOR v_old_schema, v_old_name, v_new_name IN
                    SELECT
                        n.nspname AS old_schema,
                        c.relname AS old_name,
                        CASE
                            WHEN n.nspname = 'feed' AND c.relname LIKE 'feed\_%' ESCAPE '\' THEN substr(c.relname, 6)
                            WHEN n.nspname = 'audit' AND c.relname = 'sys_audit_seal_intent' THEN 'seal_intents'
                            WHEN n.nspname = 'audit' AND c.relname LIKE 'sys\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            WHEN n.nspname = 'audit' AND c.relname IN ('audit_merkle_roots', 'audit_merkle_members') THEN substr(c.relname, 7)
                            ELSE NULL
                        END AS new_name
                    FROM pg_catalog.pg_class c
                    JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                    WHERE c.relkind IN ('r', 'p')
                      AND NOT c.relispartition
                      AND n.nspname IN ('feed', 'audit')
                      AND c.relname NOT LIKE 'sck\_%' ESCAPE '\'
                LOOP
                    IF v_new_name IS NULL OR pg_catalog.to_regclass(pg_catalog.format('%I.%I', v_old_schema, v_new_name)) IS NOT NULL THEN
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

                    EXECUTE pg_catalog.format('ALTER TABLE %I.%I RENAME TO %I', v_old_schema, v_old_name, v_new_name);
                    EXECUTE pg_catalog.format(
                        'CREATE VIEW %I.%I WITH (security_invoker = true) AS SELECT * FROM %I.%I',
                        v_old_schema, v_old_name, v_old_schema, v_new_name
                    );
                    EXECUTE pg_catalog.format('ALTER VIEW %I.%I OWNER TO feed_owner', v_old_schema, v_old_name);
                    EXECUTE pg_catalog.format('REVOKE ALL ON TABLE %I.%I FROM PUBLIC', v_old_schema, v_old_name);

                    IF v_acl IS NOT NULL THEN
                        FOR v_priv IN
                            SELECT r.rolname AS grantee, e.privilege_type
                              FROM pg_catalog.aclexplode(v_acl) e
                              JOIN pg_catalog.pg_roles r ON r.oid = e.grantee
                             WHERE e.grantee <> 0
                               AND r.rolname <> 'feed_owner'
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
                           AND r.rolname <> 'feed_owner'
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

                IF pg_catalog.to_regprocedure('audit.ensure_partition_v1(date)') IS NOT NULL THEN
                    EXECUTE replace(
                        pg_catalog.pg_get_functiondef('audit.ensure_partition_v1(date)'::regprocedure),
                        'audit.sys_audit_log',
                        'audit.audit_log'
                    );
                END IF;
                IF pg_catalog.to_regprocedure('audit.assert_partition_detachable_v1(text, interval)') IS NOT NULL THEN
                    EXECUTE replace(
                        pg_catalog.pg_get_functiondef('audit.assert_partition_detachable_v1(text, interval)'::regprocedure),
                        'audit.sys_audit_log',
                        'audit.audit_log'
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
                        nv.nspname AS schema_name,
                        cv.relname AS old_name,
                        CASE
                            WHEN nv.nspname = 'feed' AND cv.relname LIKE 'feed\_%' ESCAPE '\' THEN substr(cv.relname, 6)
                            WHEN nv.nspname = 'audit' AND cv.relname = 'sys_audit_seal_intent' THEN 'seal_intents'
                            WHEN nv.nspname = 'audit' AND cv.relname LIKE 'sys\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            WHEN nv.nspname = 'audit' AND cv.relname IN ('audit_merkle_roots', 'audit_merkle_members') THEN substr(cv.relname, 7)
                            ELSE NULL
                        END AS new_name
                    FROM pg_catalog.pg_class cv
                    JOIN pg_catalog.pg_namespace nv ON nv.oid = cv.relnamespace
                    WHERE cv.relkind = 'v' AND nv.nspname IN ('feed', 'audit')
                LOOP
                    IF v_view.new_name IS NULL OR pg_catalog.to_regclass(pg_catalog.format('%I.%I', v_view.schema_name, v_view.new_name)) IS NULL THEN
                        CONTINUE;
                    END IF;
                    EXECUTE pg_catalog.format('DROP VIEW IF EXISTS %I.%I', v_view.schema_name, v_view.old_name);
                    EXECUTE pg_catalog.format('ALTER TABLE %I.%I RENAME TO %I', v_view.schema_name, v_view.new_name, v_view.old_name);
                END LOOP;
            END $$;
            SQL);
    }
};
