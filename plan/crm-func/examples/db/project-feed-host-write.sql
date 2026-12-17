-- F5.1 · запись host-проекции проектной публикации под scoped feed_worker.
-- Существующие пакетные таблицы и их ACL сохраняются.
SET LOCAL ROLE feed_owner;
GRANT INSERT (post_id,company_id,surface_kind,surface_target_id,group_id,dept_path,kind,requires_ack,
    applicable_to_new_hires,ack_deadline_at,pinned_until,author_id) ON feed.post_meta TO feed_worker;
GRANT INSERT (post_id,company_id,surface_kind,group_id,dept_path,kind,requires_ack,pinned_until,
    author_id,title,body_plain,body_document,published_at) ON feed.stream_entries TO feed_worker;
GRANT INSERT (entity_kind,canonical_id,driver,company_id,external_id) ON feed.backend_bindings TO feed_worker;
GRANT INSERT (company_id,post_id,subject_company_id,subject_type,subject_id,ordinal) ON feed.post_subjects TO feed_worker;
CREATE POLICY project_worker_insert ON feed.post_meta FOR INSERT TO feed_worker WITH CHECK (
    surface_kind='group.feed' AND dept_path IS NULL
    AND author_id=(SELECT NULLIF(current_setting('flexcrm.actor_id',true),'')::uuid)
    AND EXISTS (SELECT FROM feed.project_group_scopes s WHERE s.company_id=post_meta.company_id AND s.group_id=post_meta.group_id
        AND s.project_id=(SELECT NULLIF(current_setting('feed.project_write_project_id',true),'')::uuid)
        AND s.acl_epoch=(SELECT NULLIF(current_setting('feed.project_write_epoch',true),'')::bigint) AND s.write_state='active')
);

-- Дополнительные строки связаны с той же scoped проекцией, созданной после проверки fence.
CREATE FUNCTION feed.matches_project_post_scope_v1(p_company uuid,p_post uuid) RETURNS boolean
LANGUAGE plpgsql SECURITY INVOKER SET search_path=pg_catalog,feed,pg_temp
AS $parent$
DECLARE linked_group uuid;
BEGIN
    SELECT p.group_id INTO linked_group FROM feed.post_meta p
    WHERE p.company_id=p_company AND p.post_id=p_post AND p.surface_kind='group.feed'
        AND p.author_id=(SELECT NULLIF(current_setting('flexcrm.actor_id',true),'')::uuid);
    IF NOT FOUND THEN
        RETURN false;
    END IF;
    PERFORM feed.lock_project_group_write_v1(p_company,
        NULLIF(current_setting('feed.project_write_project_id',true),'')::uuid,linked_group,
        NULLIF(current_setting('feed.project_write_epoch',true),'')::bigint);
    RETURN true;
END
$parent$;
REVOKE ALL ON FUNCTION feed.matches_project_post_scope_v1(uuid,uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.matches_project_post_scope_v1(uuid,uuid) TO feed_worker;

CREATE POLICY project_worker_insert ON feed.stream_entries FOR INSERT TO feed_worker WITH CHECK (
    surface_kind='group.feed' AND feed.matches_project_post_scope_v1(company_id,post_id)
    AND EXISTS (SELECT FROM feed.post_meta p WHERE p.company_id=stream_entries.company_id AND p.post_id=stream_entries.post_id
        AND p.group_id=stream_entries.group_id AND p.author_id=stream_entries.author_id)
);
CREATE POLICY project_worker_insert ON feed.backend_bindings FOR INSERT TO feed_worker WITH CHECK (
    entity_kind='post' AND driver='sockit' AND feed.matches_project_post_scope_v1(company_id,canonical_id)
);
CREATE POLICY project_worker_insert ON feed.post_subjects FOR INSERT TO feed_worker WITH CHECK (
    company_id=subject_company_id AND feed.matches_project_post_scope_v1(company_id,post_id)
);
RESET ROLE;
