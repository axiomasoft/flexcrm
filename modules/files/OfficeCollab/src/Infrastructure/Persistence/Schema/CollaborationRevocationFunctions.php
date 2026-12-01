<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;

final class CollaborationRevocationFunctions
{
    public static function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION files.collab_bump_permission(company uuid, perm_key varchar) RETURNS bigint
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE result bigint;
            BEGIN
                IF company IS NULL
                    OR company IS DISTINCT FROM NULLIF(current_setting('flexcrm.company_id', true), '')::uuid
                    OR company IS DISTINCT FROM NULLIF(current_setting('vaulter.tenant_id', true), '')::uuid
                    OR perm_key IS NULL OR perm_key !~ '^(global|(drive|node):[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}|subject:[a-z][a-z0-9_]{0,62}:[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12})$'
                THEN
                    RAISE EXCEPTION 'Invalid collaboration revocation scope' USING ERRCODE = '42501';
                END IF;
                IF NOT pg_try_advisory_xact_lock(hashtextextended('files:collab:' || company::text || ':' || perm_key, 0)) THEN
                    RAISE EXCEPTION 'Collaboration permission fence is busy' USING ERRCODE = '55P03';
                END IF;
                INSERT INTO files.v_collaboration_permission_versions AS versions (tenant_id, scope_key, version, updated_at)
                VALUES (company, perm_key, 1, clock_timestamp())
                ON CONFLICT (tenant_id, scope_key) DO UPDATE SET version = versions.version + 1, updated_at = clock_timestamp()
                RETURNING version INTO result;
                RETURN result;
            END $$;

            CREATE FUNCTION files.collab_pending_permissions()
                RETURNS TABLE (tenant_id uuid, scope_key varchar, version bigint)
            LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
                SELECT tenant_id, scope_key, version FROM files.v_collaboration_permission_versions
                WHERE published_version < version
                ORDER BY updated_at, tenant_id, scope_key LIMIT 128
            $$;

            CREATE FUNCTION files.collab_ack_permission(company uuid, perm_key varchar, sent bigint) RETURNS void
            LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
                UPDATE files.v_collaboration_permission_versions SET published_version = sent
                WHERE tenant_id = company AND scope_key = perm_key AND sent > published_version AND sent <= version
            $$;

            REVOKE ALL ON FUNCTION files.collab_bump_permission(uuid, varchar) FROM PUBLIC;
            REVOKE ALL ON FUNCTION files.collab_pending_permissions() FROM PUBLIC;
            REVOKE ALL ON FUNCTION files.collab_ack_permission(uuid, varchar, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.collab_bump_permission(uuid, varchar) TO office_files_runtime, office_files_worker;
            GRANT EXECUTE ON FUNCTION files.collab_pending_permissions(), files.collab_ack_permission(uuid, varchar, bigint) TO office_files_worker;
            SQL);
    }

    public static function drop(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION files.collab_ack_permission(uuid, varchar, bigint);
            DROP FUNCTION files.collab_pending_permissions();
            DROP FUNCTION files.collab_bump_permission(uuid, varchar);
            SQL);
    }
}
