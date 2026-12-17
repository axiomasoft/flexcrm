\set ON_ERROR_STOP on
BEGIN;
\ir project-feed-test-context.sql
DO $setup$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    project uuid := '61000000-0000-7000-8000-000000000001';
    group_id uuid := '61000000-0000-7000-8000-000000000002';
    account text := '90000000-0000-7000-8000-000000000001';
BEGIN
    IF SESSION_USER<>'feed_runtime' OR current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer/10000<>19 THEN
        RAISE EXCEPTION 'Проверка требует feed_runtime и PostgreSQL 19 *_test';
    END IF;
    PERFORM feed.lock_project_group_ensure_v1(cid,project);
    INSERT INTO feed.sck_groups(id,installation,panel,host_type,host_key,surface_kind,surface_digest,surface_incarnation,
        name,visibility,join_policy,revision,membership_generation,created_at,updated_at)
    VALUES (group_id,account,'fixture','group',cid::text||':'||group_id::text,'flexcrm.group-feed',repeat('a',64),1,
        'Project fixture','private','invite',1,1,clock_timestamp(),clock_timestamp());
    INSERT INTO feed.sck_group_members(id,group_id,actor_ref,actor_digest,state,role,revision,created_at,updated_at)
    VALUES (uuidv7(),group_id,'user:20000000-0000-7000-8000-000000000001',repeat('b',64),'active','owner',1,
        clock_timestamp(),clock_timestamp());
    IF (SELECT s.acl_epoch FROM feed.ensure_project_group_scope_v1(cid,project,group_id,1) s)<>1
        OR (SELECT s.group_id FROM feed.ensure_project_group_scope_v1(cid,project,group_id,1) s) IS DISTINCT FROM group_id THEN
        RAISE EXCEPTION 'Ensure не сохранил фактическую группу или сменил её при повторе';
    END IF;
    BEGIN
        UPDATE feed.project_group_scopes SET acl_epoch=2;
        RAISE EXCEPTION 'Runtime переписал fence напрямую';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    BEGIN
        PERFORM FROM feed.ensure_project_group_scope_v1(cid,uuidv7(),group_id,1);
        RAISE EXCEPTION 'Одна группа оказалась у двух проектов';
    EXCEPTION WHEN unique_violation THEN NULL;
    END;
    PERFORM set_config('flexcrm.company_id','10000000-0000-7000-8000-000000000002',true);
    PERFORM set_config('flexcrm.visible_company_ids','{10000000-0000-7000-8000-000000000002}',true);
    IF EXISTS (SELECT FROM feed.project_group_scopes) THEN RAISE EXCEPTION 'Проектная группа раскрылась компании Б'; END IF;
    BEGIN
        PERFORM FROM feed.apply_project_group_fence_v1(cid,project,group_id,2,'archived',uuidv7(),decode(repeat('00',32),'hex'));
        RAISE EXCEPTION 'Feed fence принял чужую компанию';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
END
$setup$;
COMMIT;
