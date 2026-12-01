<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;

final class CollaborationRevocationFunctions
{
    public static function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION files.collab_bump_permission(company uuid, perm_key varchar, wait_for_fence boolean DEFAULT true) RETURNS bigint
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE result bigint;
                    fence bigint;
            BEGIN
                IF company IS NULL
                    OR company IS DISTINCT FROM NULLIF(current_setting('flexcrm.company_id', true), '')::uuid
                    OR company IS DISTINCT FROM NULLIF(current_setting('vaulter.tenant_id', true), '')::uuid
                    OR perm_key IS NULL OR perm_key !~ '^(global|(drive|node):[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}|subject:[a-z][a-z0-9_]{0,62}:[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12})$'
                THEN
                    RAISE EXCEPTION 'Invalid collaboration revocation scope' USING ERRCODE = '42501';
                END IF;
                fence := hashtextextended('files:collab:' || company::text || ':' || perm_key, 0);
                IF wait_for_fence THEN
                    PERFORM pg_advisory_xact_lock(fence);
                ELSIF NOT pg_try_advisory_xact_lock(fence) THEN
                    RAISE EXCEPTION 'Collaboration permission fence is busy' USING ERRCODE = '55P03';
                END IF;
                INSERT INTO files.v_collaboration_permission_versions AS versions (tenant_id, scope_key, version, updated_at, changed_in)
                VALUES (company, perm_key, 1, clock_timestamp(), pg_current_xact_id())
                ON CONFLICT (tenant_id, scope_key) DO UPDATE
                    SET version = versions.version + 1, updated_at = EXCLUDED.updated_at, changed_in = EXCLUDED.changed_in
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

            CREATE FUNCTION files.collab_register_tariff_company() RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
                    account uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
            BEGIN
                IF account IS NULL OR company IS NULL
                    OR company IS DISTINCT FROM NULLIF(current_setting('vaulter.tenant_id', true), '')::uuid THEN
                    RAISE EXCEPTION 'Invalid collaboration tariff binding' USING ERRCODE = '42501';
                END IF;
                INSERT INTO files.v_collaboration_permission_versions (tenant_id, scope_key, version, updated_at, tariff_account_id)
                VALUES (company, 'global', 0, clock_timestamp(), account)
                ON CONFLICT (tenant_id, scope_key) DO NOTHING;

                UPDATE files.v_collaboration_permission_versions SET tariff_account_id = account
                WHERE tenant_id = company AND scope_key = 'global' AND tariff_account_id IS NULL;

                IF NOT EXISTS (SELECT 1 FROM files.v_collaboration_permission_versions
                    WHERE tenant_id = company AND scope_key = 'global' AND tariff_account_id = account) THEN
                    RAISE EXCEPTION 'Invalid collaboration tariff binding' USING ERRCODE = '42501';
                END IF;
            END $$;

            CREATE FUNCTION files.collab_tariff_accounts() RETURNS SETOF uuid
            LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
                SELECT DISTINCT tariff_account_id FROM files.v_collaboration_permission_versions
                WHERE tariff_account_id IS NOT NULL
            $$;

            CREATE FUNCTION files.collab_apply_tariff_epoch(account uuid, epoch bigint)
                RETURNS TABLE (company_id uuid, permission_version bigint)
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                FOR company_id IN SELECT tenant_id FROM files.v_collaboration_permission_versions
                    WHERE tariff_account_id = account AND tariff_epoch < epoch ORDER BY tenant_id
                LOOP
                    -- Serialize the epoch claim against hub writes and any other delivery of the event.
                    PERFORM pg_advisory_xact_lock(hashtextextended('files:collab:' || company_id::text || ':global', 0));
                    UPDATE files.v_collaboration_permission_versions AS versions
                    SET tariff_epoch = epoch, version = versions.version + 1,
                        updated_at = clock_timestamp(), changed_in = pg_current_xact_id()
                    WHERE tenant_id = company_id AND scope_key = 'global' AND tariff_epoch < epoch
                    RETURNING version INTO permission_version;
                    IF FOUND THEN
                        RETURN NEXT;
                    END IF;
                END LOOP;
            END $$;

            REVOKE ALL ON FUNCTION files.collab_bump_permission(uuid, varchar, boolean) FROM PUBLIC;
            REVOKE ALL ON FUNCTION files.collab_pending_permissions() FROM PUBLIC;
            REVOKE ALL ON FUNCTION files.collab_ack_permission(uuid, varchar, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.collab_bump_permission(uuid, varchar, boolean) TO office_files_runtime, office_files_worker;
            GRANT EXECUTE ON FUNCTION files.collab_pending_permissions(), files.collab_ack_permission(uuid, varchar, bigint) TO office_files_worker;
            REVOKE ALL ON FUNCTION files.collab_register_tariff_company(), files.collab_tariff_accounts(),
                files.collab_apply_tariff_epoch(uuid, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.collab_register_tariff_company() TO office_files_runtime;
            GRANT EXECUTE ON FUNCTION files.collab_tariff_accounts(), files.collab_apply_tariff_epoch(uuid, bigint) TO office_files_worker;
            SQL);
    }

    public static function drop(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION files.collab_apply_tariff_epoch(uuid, bigint);
            DROP FUNCTION files.collab_tariff_accounts();
            DROP FUNCTION files.collab_register_tariff_company();
            DROP FUNCTION files.collab_ack_permission(uuid, varchar, bigint);
            DROP FUNCTION files.collab_pending_permissions();
            DROP FUNCTION files.collab_bump_permission(uuid, varchar, boolean);
            SQL);
    }
}
