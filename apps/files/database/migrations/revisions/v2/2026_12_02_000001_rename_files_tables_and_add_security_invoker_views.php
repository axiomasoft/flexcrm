<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'files';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'office_files_owner';
    }

    protected function targetSchema(): string
    {
        return 'files';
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
                v_old_name text;
                v_new_name text;
                v_relid oid;
                v_kind "char";
                v_acl aclitem[];
                v_priv record;
                v_col record;
            BEGIN
                FOR v_old_name, v_new_name IN
                    SELECT
                        c.relname AS old_name,
                        CASE
                            WHEN c.relname = 'crm_entity_acl_entries' THEN 'entity_acl_mirrors'
                            WHEN c.relname = 'doc_legal_holds' THEN 'document_legal_holds'
                            WHEN c.relname = 'ref_org_members' THEN 'org_members_ref'
                            WHEN c.relname LIKE 'doc\_%' ESCAPE '\' THEN substr(c.relname, 5)
                            ELSE NULL
                        END AS new_name
                    FROM pg_catalog.pg_class c
                    JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                    WHERE n.nspname = 'files'
                      AND c.relkind IN ('r', 'p')
                      AND NOT c.relispartition
                      AND c.relname NOT LIKE 'v\_%' ESCAPE '\'
                LOOP
                    IF v_new_name IS NULL OR pg_catalog.to_regclass(pg_catalog.format('files.%I', v_new_name)) IS NOT NULL THEN
                        CONTINUE;
                    END IF;

                    SELECT c.oid, c.relkind, c.relacl
                      INTO v_relid, v_kind, v_acl
                      FROM pg_catalog.pg_class c
                      JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                     WHERE n.nspname = 'files' AND c.relname = v_old_name;

                    IF v_relid IS NULL OR v_kind NOT IN ('r', 'p') THEN
                        CONTINUE;
                    END IF;

                    EXECUTE pg_catalog.format('ALTER TABLE files.%I RENAME TO %I', v_old_name, v_new_name);
                    EXECUTE pg_catalog.format(
                        'CREATE VIEW files.%I WITH (security_invoker = true) AS SELECT * FROM files.%I',
                        v_old_name, v_new_name
                    );
                    EXECUTE pg_catalog.format('ALTER VIEW files.%I OWNER TO office_files_owner', v_old_name);
                    EXECUTE pg_catalog.format('REVOKE ALL ON TABLE files.%I FROM PUBLIC', v_old_name);

                    IF v_acl IS NOT NULL THEN
                        FOR v_priv IN
                            SELECT r.rolname AS grantee, e.privilege_type
                              FROM pg_catalog.aclexplode(v_acl) e
                              JOIN pg_catalog.pg_roles r ON r.oid = e.grantee
                             WHERE e.grantee <> 0
                               AND r.rolname <> 'office_files_owner'
                               AND e.privilege_type IN ('SELECT', 'INSERT', 'UPDATE', 'DELETE')
                        LOOP
                            EXECUTE pg_catalog.format(
                                'GRANT %s ON TABLE files.%I TO %I',
                                v_priv.privilege_type, v_old_name, v_priv.grantee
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
                           AND r.rolname <> 'office_files_owner'
                           AND e.privilege_type IN ('SELECT', 'INSERT', 'UPDATE')
                    LOOP
                        EXECUTE pg_catalog.format(
                            'GRANT %s (%I) ON TABLE files.%I TO %I',
                            v_col.privilege_type, v_col.attname, v_old_name, v_col.grantee
                        );
                    END LOOP;

                    EXECUTE pg_catalog.format(
                        'GRANT SELECT ON TABLE files.%I TO flexcrm_archiver, flexcrm_replicator',
                        v_old_name
                    );
                END LOOP;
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
                        cv.relname AS old_name,
                        CASE
                            WHEN cv.relname = 'crm_entity_acl_entries' THEN 'entity_acl_mirrors'
                            WHEN cv.relname = 'doc_legal_holds' THEN 'document_legal_holds'
                            WHEN cv.relname = 'ref_org_members' THEN 'org_members_ref'
                            WHEN cv.relname LIKE 'doc\_%' ESCAPE '\' THEN substr(cv.relname, 5)
                            ELSE NULL
                        END AS new_name
                    FROM pg_catalog.pg_class cv
                    JOIN pg_catalog.pg_namespace nv ON nv.oid = cv.relnamespace
                    WHERE nv.nspname = 'files' AND cv.relkind = 'v'
                LOOP
                    IF v_view.new_name IS NULL OR pg_catalog.to_regclass(pg_catalog.format('files.%I', v_view.new_name)) IS NULL THEN
                        CONTINUE;
                    END IF;
                    EXECUTE pg_catalog.format('DROP VIEW IF EXISTS files.%I', v_view.old_name);
                    EXECUTE pg_catalog.format('ALTER TABLE files.%I RENAME TO %I', v_view.new_name, v_view.old_name);
                END LOOP;
            END $$;
            SQL);
    }
};
