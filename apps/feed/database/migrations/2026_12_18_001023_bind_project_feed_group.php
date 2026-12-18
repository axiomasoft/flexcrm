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
        return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE feed.project_group_scopes (
                company_id uuid NOT NULL,
                project_id uuid NOT NULL,
                group_id uuid NOT NULL CHECK (uuid_extract_version(group_id) IS NOT DISTINCT FROM 7),
                acl_epoch bigint NOT NULL CHECK (acl_epoch > 0),
                write_state text NOT NULL CHECK (write_state IN ('active','archived')),
                last_operation_id uuid,
                last_digest bytea CHECK (octet_length(last_digest)=32),
                CHECK ((last_operation_id IS NULL) = (last_digest IS NULL)),
                PRIMARY KEY (company_id,project_id),
                UNIQUE (company_id,group_id)
            );
            ALTER TABLE feed.project_group_scopes ENABLE ROW LEVEL SECURITY;
            ALTER TABLE feed.project_group_scopes FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON feed.project_group_scopes FROM PUBLIC, feed_runtime, feed_worker;
            GRANT SELECT ON feed.project_group_scopes TO feed_runtime, feed_worker;
            DO $policies$
            DECLARE
                visible_scope text := $scope$
                    (SELECT NULLIF(current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
                    AND company_id=ANY((SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),''),
                        '{}')::uuid[])::uuid[])
                $scope$;
                scope text := visible_scope || $active$
                    AND (SELECT current_setting('flexcrm.company_mode',true)) = 'scoped'
                    AND company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
                $active$;
            BEGIN
                EXECUTE format('CREATE POLICY local_select ON feed.project_group_scopes FOR SELECT TO feed_runtime,feed_worker USING (%s)',scope);
                -- Триггер распознаёт NEW.company_id в видимости даже при пустой или другой активной компании.
                EXECUTE format('CREATE POLICY project_group_owner_select ON feed.project_group_scopes FOR SELECT TO feed_owner USING (%s)',visible_scope);
                EXECUTE format('CREATE POLICY project_group_scope_insert ON feed.project_group_scopes FOR INSERT TO feed_owner WITH CHECK (%s)',scope);
                EXECUTE format('CREATE POLICY project_group_scope_update ON feed.project_group_scopes FOR UPDATE TO feed_owner USING (%s) WITH CHECK (%s)',scope,scope);
            END
            $policies$;

            CREATE FUNCTION feed.assert_project_group_scope_v1(p_company uuid) RETURNS uuid
            LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog,feed,pg_temp
            AS $scope$
            DECLARE
                aid uuid := NULLIF(current_setting('flexcrm.account_id',true),'')::uuid;
                cid uuid := NULLIF(current_setting('flexcrm.company_id',true),'')::uuid;
                visible uuid[] := COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),'')::uuid[],ARRAY[]::uuid[]);
            BEGIN
                IF SESSION_USER NOT IN ('feed_runtime','feed_worker') OR aid IS NULL
                    OR p_company IS NULL OR p_company IS DISTINCT FROM cid OR (cid=ANY(visible)) IS DISTINCT FROM true
                    OR current_setting('flexcrm.company_mode',true) IS DISTINCT FROM 'scoped'
                    OR NULLIF(current_setting('flexcrm.actor_id',true),'')::uuid IS NULL
                    OR NULLIF(current_setting('flexcrm.active_role_id',true),'')::uuid IS NULL
                    OR NOT EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol='tenant.binding/1'
                        AND b.owner_id='tenant-postgres' AND b.resource_ref='account:'||aid::text
                        AND b.incarnation=current_setting('feed.project_binding_incarnation',true)
                        AND b.recovery_generation=current_setting('feed.project_binding_generation',true)) THEN
                    RAISE EXCEPTION 'project_feed_scope_mismatch' USING ERRCODE='42501';
                END IF;
                RETURN aid;
            END
            $scope$;
            REVOKE ALL ON FUNCTION feed.assert_project_group_scope_v1(uuid) FROM PUBLIC;

            -- Вызывается до создания пакетной группы на том же pgsql по проверенному CRM Wire.
            CREATE FUNCTION feed.lock_project_group_ensure_v1(p_company uuid,p_project uuid) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog,feed,pg_temp
            AS $ensure_lock$
            DECLARE aid uuid := feed.assert_project_group_scope_v1(p_company);
            BEGIN
                IF SESSION_USER <> 'feed_runtime' OR p_project IS NULL THEN
                    RAISE EXCEPTION 'project_feed_ensure_scope_mismatch' USING ERRCODE='42501';
                END IF;
                IF NOT pg_try_advisory_xact_lock(hashtextextended(
                    'feed.project_group.ensure:'||aid::text||':'||p_company::text||':'||p_project::text,6123)) THEN
                    RAISE EXCEPTION 'project_feed_ensure_busy' USING ERRCODE='55P03';
                END IF;
            END
            $ensure_lock$;

            CREATE FUNCTION feed.ensure_project_group_scope_v1(p_company uuid,p_project uuid,p_group uuid,p_epoch bigint)
            RETURNS feed.project_group_scopes
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog,feed,pg_temp
            AS $ensure$
            DECLARE result feed.project_group_scopes%ROWTYPE;
            BEGIN
                PERFORM feed.lock_project_group_ensure_v1(p_company,p_project);
                SELECT * INTO result FROM feed.project_group_scopes s
                WHERE s.company_id=p_company AND s.project_id=p_project FOR SHARE NOWAIT;
                IF FOUND THEN
                    IF result.group_id IS DISTINCT FROM p_group THEN
                        RAISE EXCEPTION 'project_feed_group_mismatch' USING ERRCODE='23514';
                    END IF;
                    RETURN result;
                END IF;
                INSERT INTO feed.project_group_scopes (company_id,project_id,group_id,acl_epoch,write_state)
                VALUES (p_company,p_project,p_group,p_epoch,'active') RETURNING * INTO result;
                RETURN result;
            END
            $ensure$;

            -- Для подписанного CRM fence: точная привязка, монотонная эпоха, повтор того же перехода.
            CREATE FUNCTION feed.apply_project_group_fence_v1(
                p_company uuid,p_project uuid,p_group uuid,p_epoch bigint,p_state text,p_operation uuid,p_digest bytea
            )
            RETURNS feed.project_group_scopes
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog,feed,pg_temp
            AS $fence$
            DECLARE result feed.project_group_scopes%ROWTYPE;
            BEGIN
                PERFORM feed.assert_project_group_scope_v1(p_company);
                IF SESSION_USER <> 'feed_runtime' OR p_epoch IS NULL OR p_epoch <= 0
                    OR p_state IS NULL OR p_state NOT IN ('active','archived') OR p_operation IS NULL
                    OR octet_length(p_digest) IS DISTINCT FROM 32 THEN
                    RAISE EXCEPTION 'project_feed_fence_scope_mismatch' USING ERRCODE='42501';
                END IF;
                SELECT * INTO result FROM feed.project_group_scopes s WHERE s.company_id=p_company
                    AND s.project_id=p_project AND s.group_id=p_group FOR NO KEY UPDATE NOWAIT;
                IF NOT FOUND OR p_epoch < result.acl_epoch
                    OR (p_epoch=result.acl_epoch AND (p_state IS DISTINCT FROM result.write_state
                        OR p_operation IS DISTINCT FROM result.last_operation_id OR p_digest IS DISTINCT FROM result.last_digest))
                    OR (p_epoch>result.acl_epoch AND p_operation IS NOT DISTINCT FROM result.last_operation_id)
                    OR (result.write_state='archived' AND p_state='active') THEN
                    RAISE EXCEPTION 'project_feed_fence_conflict' USING ERRCODE='23514';
                END IF;
                IF p_epoch > result.acl_epoch THEN
                    UPDATE feed.project_group_scopes s SET acl_epoch=p_epoch,write_state=p_state,
                        last_operation_id=p_operation,last_digest=p_digest
                    WHERE s.company_id=p_company AND s.project_id=p_project RETURNING * INTO result;
                END IF;
                RETURN result;
            END
            $fence$;

            -- Вызывается из SocKit MutationAuthorityFence::recheck и повторно из host commit.
            CREATE FUNCTION feed.lock_project_group_write_v1(p_company uuid,p_project uuid,p_group uuid,p_epoch bigint)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog,feed,pg_temp
            AS $writer$
            BEGIN
                PERFORM feed.assert_project_group_scope_v1(p_company);
                IF NOT EXISTS (SELECT FROM feed.project_group_scopes s
                    WHERE s.company_id=p_company AND s.project_id=p_project AND s.group_id=p_group
                      AND s.acl_epoch=p_epoch AND s.write_state='active' FOR SHARE NOWAIT) THEN
                    RAISE EXCEPTION 'project_feed_write_denied' USING ERRCODE='42501';
                END IF;
            END
            $writer$;

            -- Обычная группа без привязки сохраняет свой путь. Известная проектная группа
            -- проверяется и при вставке через старый security_invoker view.
            CREATE FUNCTION feed.guard_project_group_host_post_v1() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,feed,pg_temp
            AS $host$
            DECLARE
                project uuid := NULLIF(current_setting('feed.project_write_project_id',true),'')::uuid;
                binding_project uuid;
            BEGIN
                IF NEW.company_id IS NULL OR (NEW.company_id=ANY(COALESCE(NULLIF(
                    current_setting('flexcrm.visible_company_ids',true),'')::uuid[],ARRAY[]::uuid[]))) IS DISTINCT FROM true THEN
                    RAISE EXCEPTION 'feed_group_company_not_visible' USING ERRCODE='42501';
                END IF;
                SELECT s.project_id INTO binding_project FROM feed.project_group_scopes s
                WHERE s.company_id=NEW.company_id AND s.group_id=NEW.group_id;
                IF binding_project IS NOT NULL OR project IS NOT NULL THEN
                    PERFORM feed.lock_project_group_write_v1(NEW.company_id,project,NEW.group_id,
                        NULLIF(current_setting('feed.project_write_epoch',true),'')::bigint);
                END IF;
                RETURN NEW;
            END
            $host$;
            CREATE TRIGGER project_group_post_insert BEFORE INSERT ON feed.post_meta
                FOR EACH ROW WHEN (NEW.surface_kind='group.feed') EXECUTE FUNCTION feed.guard_project_group_host_post_v1();

            REVOKE ALL ON FUNCTION feed.lock_project_group_ensure_v1(uuid,uuid),
                feed.ensure_project_group_scope_v1(uuid,uuid,uuid,bigint),
                feed.apply_project_group_fence_v1(uuid,uuid,uuid,bigint,text,uuid,bytea),
                feed.lock_project_group_write_v1(uuid,uuid,uuid,bigint),
                feed.guard_project_group_host_post_v1() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.lock_project_group_ensure_v1(uuid,uuid),
                feed.ensure_project_group_scope_v1(uuid,uuid,uuid,bigint),
                feed.apply_project_group_fence_v1(uuid,uuid,uuid,bigint,text,uuid,bytea) TO feed_runtime;
            GRANT EXECUTE ON FUNCTION feed.lock_project_group_write_v1(uuid,uuid,uuid,bigint) TO feed_runtime,feed_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Project bindings and write fences must survive application rollback.');
    }
};
