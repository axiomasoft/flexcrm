<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'messenger'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function targetSchema(): string { return 'messenger'; }
    protected function ownerRole(): string { return 'messenger_owner'; }
    protected function allowedDatabasePattern(): string { return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/'; }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $guard = "session_user='messenger_worker'
            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='system'
            AND chatom_channel_id=(SELECT NULLIF(pg_catalog.current_setting('messenger.realtime_version_channel',true),'')::uuid)";
        $db->unprepared("CREATE POLICY realtime_version_owner_read ON messenger.channel_scopes FOR SELECT TO messenger_owner USING ({$guard});
            CREATE POLICY realtime_version_owner_lock ON messenger.channel_scopes FOR UPDATE TO messenger_owner USING ({$guard})
                WITH CHECK (false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL);");
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION messenger.read_realtime_channel_version_v1(
                p_space text, p_channel uuid, p_account uuid, p_incarnation text, p_generation text, p_lock boolean
            ) RETURNS bigint LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, messenger, pg_temp
            AS $lookup$
            DECLARE
                v_version bigint;
                v_previous_channel text := COALESCE(current_setting('messenger.realtime_version_channel',true),'');
            BEGIN
                IF session_user <> 'messenger_worker' OR p_space IS DISTINCT FROM 'msg' OR p_channel IS NULL OR p_account IS NULL OR p_lock IS NULL
                    OR p_account IS DISTINCT FROM NULLIF(current_setting('flexcrm.account_id',true),'')::uuid
                    OR current_setting('flexcrm.company_mode',true) IS DISTINCT FROM 'system'
                    OR NULLIF(current_setting('flexcrm.company_id',true),'') IS NOT NULL
                    OR NULLIF(current_setting('flexcrm.active_company_id',true),'') IS NOT NULL
                    OR NULLIF(current_setting('flexcrm.actor_id',true),'') IS NOT NULL
                    OR NULLIF(current_setting('flexcrm.active_role_id',true),'') IS NOT NULL
                    OR COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),'')::uuid[], ARRAY[]::uuid[]) <> ARRAY[]::uuid[]
                    OR NOT EXISTS (SELECT 1 FROM public.tenant_binding b WHERE b.singleton AND b.protocol='tenant.binding/1'
                        AND b.owner_id='tenant-postgres' AND b.resource_ref='account:'||p_account::text
                        AND b.incarnation=p_incarnation AND b.recovery_generation=p_generation) THEN
                    RAISE EXCEPTION 'realtime_channel_scope_denied' USING ERRCODE='42501';
                END IF;
                PERFORM set_config('messenger.realtime_version_channel',p_channel::text,true);
                IF p_lock THEN
                    SELECT acl_version INTO v_version FROM messenger.channel_scopes WHERE chatom_channel_id=p_channel FOR SHARE;
                ELSE
                    SELECT acl_version INTO v_version FROM messenger.channel_scopes WHERE chatom_channel_id=p_channel;
                END IF;
                PERFORM set_config('messenger.realtime_version_channel',v_previous_channel,true);
                RETURN v_version;
            END;
            $lookup$;
            REVOKE ALL ON FUNCTION messenger.read_realtime_channel_version_v1(text,uuid,uuid,text,text,boolean) FROM PUBLIC, messenger_runtime, messenger_maintenance, messenger_migrator;
            GRANT EXECUTE ON FUNCTION messenger.read_realtime_channel_version_v1(text,uuid,uuid,text,text,boolean) TO messenger_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared('DROP FUNCTION messenger.read_realtime_channel_version_v1(text,uuid,uuid,text,text,boolean)');
        $db->unprepared('DROP POLICY realtime_version_owner_read ON messenger.channel_scopes; DROP POLICY realtime_version_owner_lock ON messenger.channel_scopes');
    }
};
