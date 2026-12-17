\set ON_ERROR_STOP on
BEGIN;
\ir project-feed-test-context.sql
DO $deny$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    project uuid := '61000000-0000-7000-8000-000000000001';
    g uuid := '61000000-0000-7000-8000-000000000002';
    op uuid := '61000000-0000-7000-8000-000000000005';
    digest bytea := decode(repeat('cc',32),'hex');
    wrong_company text;
BEGIN
    BEGIN
        PERFORM feed.lock_project_group_write_v1(cid,project,g,1);
        RAISE EXCEPTION 'SocKit guard принял старую эпоху';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    IF SESSION_USER='feed_runtime' THEN
        IF NOT EXISTS (SELECT FROM feed.apply_project_group_fence_v1(cid,project,g,2,'archived',op,digest)
            WHERE last_operation_id=op AND last_digest=digest) THEN
            RAISE EXCEPTION 'Не повторился исходный fence';
        END IF;
        BEGIN
            PERFORM FROM feed.apply_project_group_fence_v1(cid,project,g,2,'archived',op,decode(repeat('dd',32),'hex'));
            RAISE EXCEPTION 'Fence повторился с изменённым digest';
        EXCEPTION WHEN check_violation THEN NULL;
        END;
        BEGIN
            PERFORM FROM feed.apply_project_group_fence_v1(cid,project,g,2,'archived',uuidv7(),digest);
            RAISE EXCEPTION 'Fence повторился с другим operation ID';
        EXCEPTION WHEN check_violation THEN NULL;
        END;
        BEGIN
            PERFORM FROM feed.apply_project_group_fence_v1(cid,project,g,3,'active',uuidv7(),digest);
            RAISE EXCEPTION 'Новая эпоха открыла архив';
        EXCEPTION WHEN check_violation THEN NULL;
        END;
        -- Старый view + отсутствие GUC проектного допуска + попытка использовать holding.
        PERFORM set_config('feed.project_write_project_id','',true);
        PERFORM set_config('flexcrm.company_mode','holding_all',true);
        PERFORM set_config('flexcrm.visible_company_ids','{10000000-0000-7000-8000-000000000001,10000000-0000-7000-8000-000000000002}',true);
        FOREACH wrong_company IN ARRAY ARRAY['','10000000-0000-7000-8000-000000000002'] LOOP
            PERFORM set_config('flexcrm.company_id',wrong_company,true);
            BEGIN
                INSERT INTO feed.post_meta (post_id,company_id,surface_kind,surface_target_id,group_id,kind,author_id)
                VALUES (uuidv7(),cid,'group.feed',g,g,'post','20000000-0000-7000-8000-000000000001');
                RAISE EXCEPTION 'Проект распознан только при совпадении активной компании';
            EXCEPTION WHEN insufficient_privilege THEN
                IF SQLERRM <> 'project_feed_scope_mismatch' THEN RAISE; END IF;
            END;
        END LOOP;
    END IF;
    PERFORM set_config('flexcrm.company_id',cid::text,true);
    PERFORM set_config('flexcrm.company_mode','scoped',true);
    PERFORM set_config('flexcrm.visible_company_ids',ARRAY[cid]::text,true);
    PERFORM set_config('feed.project_write_project_id',project::text,true);
    PERFORM set_config('feed.project_write_epoch','1',true);
    BEGIN
        INSERT INTO feed.post_meta (post_id,company_id,surface_kind,surface_target_id,group_id,kind,author_id)
        VALUES ('61000000-0000-7000-8000-000000000004',cid,'group.feed',g,g,'post',
            '20000000-0000-7000-8000-000000000001');
        RAISE EXCEPTION 'После архива сохранился host post ранее подтверждённого эффекта';
    EXCEPTION WHEN insufficient_privilege THEN
        IF SQLERRM <> 'project_feed_write_denied' THEN RAISE; END IF;
    END;
    IF EXISTS (SELECT FROM feed.post_meta WHERE post_id='61000000-0000-7000-8000-000000000004') THEN
        RAISE EXCEPTION 'Принят ранее не закреплённый host post';
    END IF;
END
$deny$;
ROLLBACK;
