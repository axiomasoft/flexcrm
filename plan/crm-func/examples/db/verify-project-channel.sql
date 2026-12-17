\set ON_ERROR_STOP on
BEGIN;
SET LOCAL search_path = pg_catalog, pg_temp;
DO $catalog$
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer / 10000 <> 19
        OR NOT EXISTS (SELECT FROM pg_attribute WHERE attrelid='messenger.channel_scopes'::regclass
            AND attname='project_id' AND atttypid='uuid'::regtype AND NOT attnotnull AND NOT atthasdef)
        OR EXISTS (SELECT FROM pg_attribute WHERE attrelid='messenger.msg_channel_scopes'::regclass
            AND attname='project_id' AND NOT attisdropped)
        OR NOT EXISTS (SELECT FROM pg_index i WHERE i.indexrelid='messenger.channel_scopes_company_project_uidx'::regclass
            AND i.indisvalid AND i.indisready AND i.indisunique AND i.indnkeyatts=2
            AND pg_get_indexdef(i.indexrelid,1,true)='company_id'
            AND pg_get_indexdef(i.indexrelid,2,true)='project_id'
            AND pg_get_expr(i.indpred,i.indrelid)='(project_id IS NOT NULL)')
        OR NOT EXISTS (SELECT FROM pg_constraint WHERE conrelid='messenger.channel_scopes'::regclass
            AND conname='channel_scopes_project_private' AND convalidated) THEN
        RAISE EXCEPTION 'Неверный каталог проектного канала';
    END IF;
END
$catalog$;

SET LOCAL SESSION AUTHORIZATION messenger_runtime;
SET LOCAL flexcrm.account_id='9a000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_mode='scoped';
SET LOCAL flexcrm.actor_id='2a000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_role_id='4a000000-0000-7000-8000-000000000001';
DO $channel$
DECLARE
    a uuid := '1a000000-0000-7000-8000-000000000001';
    b uuid := '1a000000-0000-7000-8000-000000000003';
    actor uuid := '2a000000-0000-7000-8000-000000000001';
    project uuid := uuidv7();
    channel_a uuid := uuidv7();
    channel_b uuid := uuidv7();
    other_channel uuid := uuidv7();
BEGIN
    PERFORM set_config('flexcrm.company_id',a::text,true);
    PERFORM set_config('flexcrm.visible_company_ids',ARRAY[a]::text,true);
    BEGIN
        INSERT INTO messenger.channel_scopes (chatom_channel_id,company_id,project_id,visibility_scope,channel_kind,created_by)
        VALUES (channel_a,a,project,'company_private','team_private',actor);
        RAISE EXCEPTION 'Проектный канал записан без физического Chatom channel';
    EXCEPTION WHEN foreign_key_violation THEN NULL;
    END;
    INSERT INTO messenger.chatom_msg_channels (id,type,title,created_by_type,created_by_id,member_count)
    VALUES (channel_a,'team_private','Scope project A','user',actor::text,1),
        (channel_b,'team_private','Scope project B','user',actor::text,1),
        (other_channel,'team_private','Scope project duplicate','user',actor::text,1);
    INSERT INTO messenger.chatom_msg_members (id,channel_id,actor_type,actor_id,channel_role,joined_at)
    VALUES (uuidv7(),channel_a,'user',actor::text,'owner',clock_timestamp());
    INSERT INTO messenger.channel_scopes (chatom_channel_id,company_id,project_id,visibility_scope,channel_kind,created_by)
    VALUES (channel_a,a,project,'company_private','team_private',actor);
    BEGIN
        INSERT INTO messenger.channel_scopes (chatom_channel_id,company_id,project_id,visibility_scope,channel_kind,created_by)
        VALUES (other_channel,a,project,'company_private','team_private',actor);
        RAISE EXCEPTION 'Один проект получил второй канал';
    EXCEPTION WHEN unique_violation THEN NULL;
    END;
    BEGIN
        INSERT INTO messenger.channel_scopes (chatom_channel_id,company_id,project_id,visibility_scope,channel_kind,created_by)
        VALUES (other_channel,a,uuidv7(),'company_public','team_private',actor);
        RAISE EXCEPTION 'Публичный канал получил привязку проекта';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    -- Прежняя запись через автоматически обновляемый совместимый view.
    INSERT INTO messenger.msg_channel_scopes (chatom_channel_id,company_id,visibility_scope,channel_kind,created_by)
    VALUES (other_channel,a,'company_private','team_private',actor);
    IF NOT EXISTS (SELECT FROM messenger.channel_scopes WHERE chatom_channel_id=other_channel AND project_id IS NULL) THEN
        RAISE EXCEPTION 'Старая запись канала не сохранилась';
    END IF;
    PERFORM set_config('flexcrm.company_id',b::text,true);
    PERFORM set_config('flexcrm.visible_company_ids',ARRAY[b]::text,true);
    INSERT INTO messenger.channel_scopes (chatom_channel_id,company_id,project_id,visibility_scope,channel_kind,created_by)
    VALUES (channel_b,b,project,'company_private','team_private',actor);
    IF EXISTS (SELECT FROM messenger.channel_scopes s JOIN messenger.chatom_msg_channels c ON c.id=s.chatom_channel_id
        WHERE s.chatom_channel_id=channel_a AND s.project_id=project) THEN
        RAISE EXCEPTION 'Другая компания получила проектный канал через scope';
    END IF;
    PERFORM set_config('flexcrm.company_id',a::text,true);
    PERFORM set_config('flexcrm.visible_company_ids',ARRAY[a]::text,true);
    IF (SELECT count(*) FROM messenger.channel_scopes s
        JOIN messenger.chatom_msg_channels c ON c.id=s.chatom_channel_id
        JOIN messenger.chatom_msg_members m ON m.channel_id=c.id AND m.actor_type='user' AND m.actor_id=actor::text
            AND m.left_at IS NULL
        WHERE s.project_id=project AND s.company_id=a AND c.type='team_private') <> 1 THEN
        RAISE EXCEPTION 'Проектный канал не связывается с Chatom и активным участником';
    END IF;
END
$channel$;
RESET SESSION AUTHORIZATION;
ROLLBACK;
\echo Проверены проектный канал, Chatom FK, scoped UNIQUE и старый view под messenger_runtime.
