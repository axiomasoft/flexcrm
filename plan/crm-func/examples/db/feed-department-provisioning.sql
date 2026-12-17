-- F5.1 · SQL-предпосылка публичного SocKit SurfaceInstances::create для отдела.
-- Проверенный supervisor и его разрешение назначаются только в приложении,
-- отдельно от назначения actor/lease публикации.
SET LOCAL ROLE feed_owner;
CREATE FUNCTION feed.matches_department_provision_scope_v1(
    p_installation text,p_panel text,p_type text,p_host text,p_kind text
) RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,feed,pg_temp
AS $department$
DECLARE
    cid uuid;
    department_id uuid := NULLIF(current_setting('feed.department_provision_id',true),'')::uuid;
    department_path ext.ltree := NULLIF(current_setting('feed.department_provision_path',true),'')::ext.ltree;
BEGIN
    IF SESSION_USER <> 'feed_worker' OR department_id IS NULL
        OR NULLIF(current_setting('feed.department_provision_key',true),'') IS NULL
        OR NULLIF(current_setting('flexcrm.actor_id',true),'')::uuid IS NULL
        OR NULLIF(current_setting('flexcrm.active_role_id',true),'')::uuid IS NULL
        OR p_installation IS DISTINCT FROM current_setting('flexcrm.account_id',true)
        OR p_panel IS DISTINCT FROM 'flexcrm.social' OR p_type IS DISTINCT FROM 'department'
        OR p_kind IS DISTINCT FROM 'flexcrm.department-feed' OR p_host IS DISTINCT FROM department_id::text THEN
        RETURN false;
    END IF;
    cid := feed.assert_publication_worker_scope_v1();
    RETURN cid IS NOT NULL AND COALESCE(feed.feed_department_matches_v1(cid,department_id,department_path),false);
END
$department$;
REVOKE ALL ON FUNCTION feed.matches_department_provision_scope_v1(text,text,text,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.matches_department_provision_scope_v1(text,text,text,text,text) TO feed_worker;

CREATE POLICY department_provision_read ON feed.sck_surface_instances FOR SELECT TO feed_worker
    USING (feed.matches_department_provision_scope_v1(installation,panel,host_type,host_key,kind));
CREATE POLICY department_provision_lock ON feed.sck_surface_instances FOR UPDATE TO feed_worker
    USING (feed.matches_department_provision_scope_v1(installation,panel,host_type,host_key,kind)) WITH CHECK (false);
CREATE POLICY department_provision_create ON feed.sck_surface_instances FOR INSERT TO feed_worker WITH CHECK (
    incarnation=1 AND revision=1 AND privacy_generation=1 AND source_generation=1
    AND lifecycle='live' AND deleted_at IS NULL
    AND feed.matches_department_provision_scope_v1(installation,panel,host_type,host_key,kind)
);
CREATE POLICY department_provision_tombstone_read ON feed.sck_tombstones FOR SELECT TO feed_worker
    USING (feed.matches_department_provision_scope_v1(installation,panel,host_type,host_key,kind));
CREATE POLICY department_provision_outbox ON feed.sck_outbox FOR INSERT TO feed_worker
    WITH CHECK (incarnation=1 AND feed.matches_department_provision_scope_v1(installation,panel,host_type,host_key,kind));

CREATE FUNCTION feed.matches_department_provision_receipt_v1(
    p_namespace text,p_key text,p_digest text,p_actor_ref text,p_actor_kind text,p_on_behalf_of text,p_guard text
) RETURNS boolean LANGUAGE plpgsql SECURITY INVOKER SET search_path=pg_catalog,feed,pg_temp
AS $receipt$
DECLARE
    aid text := NULLIF(current_setting('flexcrm.account_id',true),'');
    target text := NULLIF(current_setting('feed.department_provision_id',true),'');
BEGIN
    IF p_actor_ref IS DISTINCT FROM 'service:feed-surface-provisioner' OR p_actor_kind IS DISTINCT FROM 'service'
        OR target IS NULL OR p_namespace IS DISTINCT FROM aid||'/flexcrm.social/feed.surfaces/sockit.surfaces.create'
        OR p_key IS DISTINCT FROM current_setting('feed.department_provision_key',true)
        OR p_digest IS DISTINCT FROM current_setting('feed.department_provision_digest',true)
        OR p_on_behalf_of IS DISTINCT FROM 'user:'||NULLIF(current_setting('flexcrm.actor_id',true),'')
        OR (p_guard::jsonb #>> '{surface,host}') IS DISTINCT FROM 'department:'||target THEN
        RETURN false;
    END IF;
    RETURN feed.matches_department_provision_scope_v1(aid,'flexcrm.social','department',target,'flexcrm.department-feed');
END
$receipt$;
REVOKE ALL ON FUNCTION feed.matches_department_provision_receipt_v1(text,text,text,text,text,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.matches_department_provision_receipt_v1(text,text,text,text,text,text,text) TO feed_worker;
CREATE POLICY department_provision_receipt_read ON feed.sck_receipts FOR SELECT TO feed_worker
    USING (feed.matches_department_provision_receipt_v1(namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context));
CREATE POLICY department_provision_receipt_insert ON feed.sck_receipts FOR INSERT TO feed_worker WITH CHECK (
    outcome IS NULL AND feed.matches_department_provision_receipt_v1(namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context));
CREATE POLICY department_provision_receipt_settle ON feed.sck_receipts FOR UPDATE TO feed_worker
    USING (feed.matches_department_provision_receipt_v1(namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context))
    WITH CHECK (outcome IN ('confirmed','rejected')
        AND feed.matches_department_provision_receipt_v1(namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context));
RESET ROLE;
