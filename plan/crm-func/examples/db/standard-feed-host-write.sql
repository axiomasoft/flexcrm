-- F5.1 · делегированная квитанция SocKit и scoped host commit.
-- Контекст устанавливает доверенный worker из сохранённого намерения перед каждой транзакцией.
SET LOCAL ROLE feed_owner;
CREATE FUNCTION feed.active_publication_tx_v1()
RETURNS TABLE (account_id uuid,company_id uuid,actor_id uuid,post_id uuid,surface text,target uuid,department_path ext.ltree)
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,feed,pg_temp
AS $active$
DECLARE
    aid uuid := NULLIF(current_setting('flexcrm.account_id',true),'')::uuid;
    cid uuid;
    target_id uuid := NULLIF(current_setting('feed.publication_target_id',true),'')::uuid;
    requested_surface text := NULLIF(current_setting('feed.publication_surface',true),'');
BEGIN
    IF NULLIF(current_setting('feed.publication_intent_id',true),'') IS NULL THEN
        RETURN;
    END IF;
    cid := feed.assert_publication_worker_scope_v1();
    IF NULLIF(current_setting('flexcrm.active_role_id',true),'')::uuid IS NULL THEN
        RETURN;
    END IF;
    IF (requested_surface='company.feed' AND cid IS NOT NULL AND target_id=cid)
        OR (requested_surface='holding.feed' AND cid IS NULL AND target_id=aid)
        OR (requested_surface IN ('group.feed','dept.feed') AND cid IS NOT NULL AND target_id IS NOT NULL) THEN
        RETURN QUERY SELECT i.account_id,i.company_id,i.actor_id,i.post_id,requested_surface,target_id,i.department_path
        FROM feed.publication_intents i
        WHERE i.account_id=aid AND i.company_id IS NOT DISTINCT FROM cid
            AND i.origin_company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
            AND i.id=NULLIF(current_setting('feed.publication_intent_id',true),'')::uuid
            AND i.actor_id=NULLIF(current_setting('flexcrm.actor_id',true),'')::uuid
            AND i.surface_kind=requested_surface AND i.surface_target_id=target_id
            AND (i.surface_kind<>'dept.feed' OR feed.feed_department_matches_v1(i.company_id,i.surface_target_id,i.department_path))
            AND i.input_digest=decode(NULLIF(current_setting('feed.publication_input_digest',true),''),'hex')
            AND i.state IN ('submitting','uncertain')
            AND i.lease_token=NULLIF(current_setting('feed.publication_lease_token',true),'')::uuid
            AND i.fencing_token=NULLIF(current_setting('feed.publication_fence',true),'')::bigint
            AND i.lease_incarnation=current_setting('feed.publication_incarnation',true)
            AND i.lease_generation=current_setting('feed.publication_recovery_generation',true)
            AND i.lease_expires_at>clock_timestamp() FOR NO KEY UPDATE NOWAIT;
    END IF;
END
$active$;
REVOKE ALL ON FUNCTION feed.active_publication_tx_v1() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.active_publication_tx_v1() TO feed_worker;

CREATE FUNCTION feed.matches_publication_receipt_v1(p_namespace text,p_key text,p_digest text,p_actor_ref text,
    p_actor_kind text,p_on_behalf_of text,p_guard text)
RETURNS boolean LANGUAGE plpgsql SECURITY INVOKER SET search_path=pg_catalog,feed,pg_temp
AS $receipt$
BEGIN
    IF p_actor_ref IS DISTINCT FROM 'service:feed-publisher' OR p_actor_kind IS DISTINCT FROM 'service' THEN
        RETURN false;
    END IF;
    RETURN EXISTS (SELECT FROM feed.active_publication_tx_v1() i
        WHERE p_namespace=i.account_id::text||'/flexcrm.social/feed.posts/posts.create'
        AND p_key=i.post_id::text
        AND p_digest=current_setting('feed.publication_sockit_digest',true)
        AND p_on_behalf_of='user:'||i.actor_id::text
        AND p_guard::jsonb #>> '{surface,host}'=CASE i.surface
            WHEN 'company.feed' THEN 'company:'||i.target::text
            WHEN 'holding.feed' THEN 'holding:'||i.target::text
            WHEN 'group.feed' THEN 'group:'||i.company_id::text||':'||i.target::text
            WHEN 'dept.feed' THEN 'department:'||i.target::text
        END
        AND (i.surface<>'dept.feed' OR feed.can_read_feed_audience_v1(i.company_id,i.surface,i.department_path,NULL))
        AND (i.surface<>'group.feed' OR feed.can_read_feed_audience_v1(i.company_id,i.surface,NULL,i.target)));
END
$receipt$;
REVOKE ALL ON FUNCTION feed.matches_publication_receipt_v1(text,text,text,text,text,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.matches_publication_receipt_v1(text,text,text,text,text,text,text) TO feed_worker;
CREATE POLICY delegated_feed_receipt_read ON feed.sck_receipts FOR SELECT TO feed_worker
    USING (feed.matches_publication_receipt_v1(namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context));
CREATE POLICY delegated_feed_receipt_insert ON feed.sck_receipts FOR INSERT TO feed_worker WITH CHECK (
    outcome IS NULL AND feed.matches_publication_receipt_v1(namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context));
-- ReceiptLedger locks the confirmed winner with SELECT FOR UPDATE during replay.
-- Visibility for locking is independent of permission to replace a settled outcome.
CREATE POLICY delegated_feed_receipt_settle ON feed.sck_receipts FOR UPDATE TO feed_worker
    USING (feed.matches_publication_receipt_v1(namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context))
    WITH CHECK (outcome IN ('confirmed','rejected')
        AND feed.matches_publication_receipt_v1(namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context));
CREATE FUNCTION feed.keep_delegated_publication_receipt_v1() RETURNS trigger
LANGUAGE plpgsql SECURITY INVOKER SET search_path=pg_catalog,feed,pg_temp
AS $terminal$
BEGIN
    IF OLD.outcome IS NOT NULL THEN
        RAISE EXCEPTION 'publication_receipt_terminal' USING ERRCODE='42501';
    END IF;
    IF ROW(OLD.id,OLD.namespace,OLD.command_key,OLD.digest,OLD.actor_ref,OLD.actor_kind,OLD.on_behalf_of,OLD.guard_context)
        IS DISTINCT FROM ROW(NEW.id,NEW.namespace,NEW.command_key,NEW.digest,NEW.actor_ref,NEW.actor_kind,NEW.on_behalf_of,NEW.guard_context) THEN
        RAISE EXCEPTION 'publication_receipt_identity_immutable' USING ERRCODE='42501';
    END IF;
    RETURN NEW;
END
$terminal$;
REVOKE ALL ON FUNCTION feed.keep_delegated_publication_receipt_v1() FROM PUBLIC;
CREATE TRIGGER keep_delegated_publication_receipt BEFORE UPDATE ON feed.sck_receipts
    FOR EACH ROW WHEN (OLD.actor_kind='service' AND OLD.actor_ref IN ('service:feed-publisher','service:feed-surface-provisioner'))
    EXECUTE FUNCTION feed.keep_delegated_publication_receipt_v1();

-- Обычная пакетная RLS трактует UUID в host_key как company. Для отдела
-- проверяем другую форму ключа через проверенный intent и канонический ltree.
CREATE FUNCTION feed.matches_publication_department_v1(p_installation text,p_panel text,p_type text,p_host text,p_kind text)
RETURNS boolean LANGUAGE plpgsql SECURITY INVOKER SET search_path=pg_catalog,feed,pg_temp
AS $department$
BEGIN
    IF p_type IS DISTINCT FROM 'department' OR p_panel IS DISTINCT FROM 'flexcrm.social'
        OR p_kind IS DISTINCT FROM 'flexcrm.department-feed' THEN
        RETURN false;
    END IF;
    RETURN EXISTS (SELECT FROM feed.active_publication_tx_v1() i WHERE i.surface='dept.feed'
        AND i.account_id::text=p_installation AND i.target::text=p_host
        AND feed.can_read_feed_audience_v1(i.company_id,i.surface,i.department_path,NULL));
END
$department$;
REVOKE ALL ON FUNCTION feed.matches_publication_department_v1(text,text,text,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.matches_publication_department_v1(text,text,text,text,text) TO feed_worker;
CREATE POLICY department_publication_select ON feed.sck_posts FOR SELECT TO feed_worker
    USING (feed.matches_publication_department_v1(installation,panel,host_type,host_key,surface_kind));
CREATE POLICY department_publication_insert ON feed.sck_posts FOR INSERT TO feed_worker
    WITH CHECK (author_ref='service:feed-publisher' AND revision=1
        AND feed.matches_publication_department_v1(installation,panel,host_type,host_key,surface_kind));
CREATE POLICY department_publication_select ON feed.sck_surface_instances FOR SELECT TO feed_worker
    USING (feed.matches_publication_department_v1(installation,panel,host_type,host_key,kind));
CREATE POLICY department_publication_lock ON feed.sck_surface_instances FOR UPDATE TO feed_worker
    USING (feed.matches_publication_department_v1(installation,panel,host_type,host_key,kind)) WITH CHECK (false);
CREATE POLICY department_publication_insert ON feed.sck_outbox FOR INSERT TO feed_worker
    WITH CHECK (feed.matches_publication_department_v1(installation,panel,host_type,host_key,kind));
-- Posts::result() открывает точную подтверждённую ревизию после commit SocKit.
CREATE POLICY department_publication_revision_read ON feed.sck_post_revisions FOR SELECT TO feed_worker
    USING (EXISTS (SELECT FROM feed.active_publication_tx_v1() i
        JOIN feed.sck_receipts r ON r.namespace=i.account_id::text||'/flexcrm.social/feed.posts/posts.create'
            AND r.command_key=i.post_id::text
        JOIN feed.sck_posts p ON p.id=sck_post_revisions.post_id AND r.resource->>'id'=p.id::text
        WHERE i.surface='dept.feed' AND p.author_ref='service:feed-publisher'
          AND r.outcome='confirmed' AND r.revision=sck_post_revisions.revision
          AND r.resource->>'kind'='post' AND r.resource->>'panel'='flexcrm.social'
          AND feed.matches_publication_department_v1(p.installation,p.panel,p.host_type,p.host_key,p.surface_kind)
          AND feed.matches_publication_receipt_v1(r.namespace,r.command_key,r.digest,r.actor_ref,
              r.actor_kind,r.on_behalf_of,r.guard_context)));
CREATE POLICY department_publication_insert ON feed.sck_post_revisions FOR INSERT TO feed_worker
    WITH CHECK (actor_ref='service:feed-publisher' AND action='create' AND revision=1 AND EXISTS (
        SELECT FROM feed.sck_posts p WHERE p.id=sck_post_revisions.post_id AND p.author_ref='service:feed-publisher'
            AND feed.matches_publication_department_v1(p.installation,p.panel,p.host_type,p.host_key,p.surface_kind)));

-- Этот предикат выполняется с нативной ролью worker и её прежним SocKit SELECT.
CREATE FUNCTION feed.matches_standard_post_v1(p_post uuid,p_company uuid,p_surface text,p_target uuid,p_author uuid,p_department ext.ltree)
RETURNS boolean LANGUAGE sql SECURITY INVOKER SET search_path=pg_catalog,feed,pg_temp
BEGIN ATOMIC
    SELECT CASE WHEN p_surface IN ('company.feed','holding.feed','dept.feed','group.feed') THEN EXISTS (SELECT FROM feed.active_publication_tx_v1() i
        JOIN feed.sck_receipts r ON r.namespace=i.account_id::text||'/flexcrm.social/feed.posts/posts.create'
            AND r.command_key=i.post_id::text
        JOIN feed.sck_posts p ON p.id=NULLIF(current_setting('feed.publication_package_post_id',true),'')::uuid
            AND p.installation=i.account_id::text AND p.host_key=CASE WHEN i.surface='group.feed'
                THEN i.company_id::text||':'||i.target::text ELSE i.target::text END
            AND p.panel='flexcrm.social' AND p.publication_state='published'
            AND p.host_type=CASE i.surface WHEN 'company.feed' THEN 'company' WHEN 'holding.feed' THEN 'holding'
                WHEN 'dept.feed' THEN 'department' WHEN 'group.feed' THEN 'group' END
            AND ((i.surface='company.feed' AND p.surface_kind IN ('flexcrm.company-feed','flexcrm.announcements'))
                OR (i.surface='holding.feed' AND p.surface_kind='flexcrm.holding-feed')
                OR (i.surface='dept.feed' AND p.surface_kind='flexcrm.department-feed')
                OR (i.surface='group.feed' AND p.surface_kind='flexcrm.group-feed'))
        WHERE i.post_id=p_post AND i.company_id IS NOT DISTINCT FROM p_company
            AND i.surface=p_surface AND i.target=p_target AND i.actor_id=p_author
            AND i.department_path::text IS NOT DISTINCT FROM p_department::text
            AND (i.surface<>'group.feed' OR (EXISTS (SELECT FROM feed.sck_groups g WHERE g.id=i.target
                AND g.installation=i.account_id::text AND g.host_type='group'
                AND g.host_key=i.company_id::text||':'||i.target::text)
                AND NOT EXISTS (SELECT FROM feed.project_group_scopes g WHERE g.company_id=i.company_id AND g.group_id=i.target)))
            AND feed.can_read_feed_audience_v1(i.company_id,i.surface,i.department_path,
                CASE WHEN i.surface='group.feed' THEN i.target END)
            AND r.outcome='confirmed' AND r.resource->>'id'=p.id::text AND r.resource->>'kind'='post'
            AND r.resource->>'panel'='flexcrm.social'
            AND feed.matches_publication_receipt_v1(r.namespace,r.command_key,r.digest,r.actor_ref,
                r.actor_kind,r.on_behalf_of,r.guard_context)) ELSE false END;
END;
REVOKE ALL ON FUNCTION feed.matches_standard_post_v1(uuid,uuid,text,uuid,uuid,ext.ltree) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.matches_standard_post_v1(uuid,uuid,text,uuid,uuid,ext.ltree) TO feed_worker;

CREATE POLICY standard_worker_insert ON feed.post_meta FOR INSERT TO feed_worker WITH CHECK (
    (surface_kind<>'holding.feed' OR NOT requires_ack)
    AND feed.matches_standard_post_v1(post_id,company_id,surface_kind,surface_target_id,author_id,dept_path)
);
CREATE FUNCTION feed.matches_standard_host_child_v1(p_company uuid,p_post uuid) RETURNS boolean
LANGUAGE sql SECURITY INVOKER SET search_path=pg_catalog,feed,pg_temp
BEGIN ATOMIC
    SELECT EXISTS (SELECT FROM feed.post_meta p WHERE p.company_id IS NOT DISTINCT FROM p_company
        AND p.post_id=p_post AND feed.matches_standard_post_v1(p.post_id,p.company_id,p.surface_kind,p.surface_target_id,p.author_id,p.dept_path));
END;
REVOKE ALL ON FUNCTION feed.matches_standard_host_child_v1(uuid,uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.matches_standard_host_child_v1(uuid,uuid) TO feed_worker;
CREATE POLICY standard_worker_insert ON feed.stream_entries FOR INSERT TO feed_worker WITH CHECK (
    feed.matches_standard_host_child_v1(company_id,post_id)
    AND EXISTS (SELECT FROM feed.post_meta p WHERE p.company_id IS NOT DISTINCT FROM stream_entries.company_id
        AND p.post_id=stream_entries.post_id AND p.surface_kind=stream_entries.surface_kind AND p.author_id=stream_entries.author_id
        AND p.group_id IS NOT DISTINCT FROM stream_entries.group_id
        AND p.dept_path::text IS NOT DISTINCT FROM stream_entries.dept_path::text
        AND p.kind=stream_entries.kind AND p.requires_ack=stream_entries.requires_ack)
);
CREATE POLICY standard_worker_insert ON feed.backend_bindings FOR INSERT TO feed_worker WITH CHECK (
    entity_kind='post' AND driver='sockit' AND external_id=current_setting('feed.publication_package_post_id',true)
    AND feed.matches_standard_host_child_v1(company_id,canonical_id)
);
CREATE POLICY standard_worker_insert ON feed.post_subjects FOR INSERT TO feed_worker WITH CHECK (
    (company_id=subject_company_id OR (company_id IS NULL AND subject_company_id=ANY(
        (SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),''),'{}')::uuid[])::uuid[])))
    AND feed.matches_standard_host_child_v1(company_id,post_id)
);
-- Ни одной возможности записи для владельца через эти политики.
-- Узкие SELECT только для проверки терминального перехода из definer.
DO $policies$
DECLARE target text;
BEGIN
    FOREACH target IN ARRAY ARRAY['post_meta','stream_entries','backend_bindings'] LOOP
        EXECUTE format('CREATE POLICY publication_projection_visible ON feed.%I FOR SELECT TO feed_owner USING (
            SESSION_USER=''feed_worker'' AND (SELECT feed.publication_context_valid_v1()) AND ((company_id=(SELECT NULLIF(current_setting(''flexcrm.company_id'',true),'''')::uuid)
                AND (SELECT current_setting(''flexcrm.company_mode'',true))=''scoped''
                AND company_id=ANY((SELECT COALESCE(NULLIF(current_setting(''flexcrm.visible_company_ids'',true),''''),''{}'')::uuid[])::uuid[]))
                OR (company_id IS NULL AND (SELECT current_setting(''flexcrm.company_mode'',true))=''holding_all'')))',target);
    END LOOP;
END
$policies$;
RESET ROLE;
