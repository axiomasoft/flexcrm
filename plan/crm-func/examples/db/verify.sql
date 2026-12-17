\set ON_ERROR_STOP on
BEGIN;
SET LOCAL search_path = pg_catalog, pg_temp;
DO $catalog$
DECLARE
    r record;
    v_oid regclass;
    t_oid regclass;
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer / 10000 <> 19 THEN
        RAISE EXCEPTION 'Проверка ожидает PostgreSQL 19 и базу *_test';
    END IF;
    IF (SELECT count(*) FROM meta.schema_migrations) <> 104 THEN
        RAISE EXCEPTION 'Ожидается журнал чистого шаблона ревизии 4694c889';
    END IF;
    IF to_regclass('files.canvas_documents') IS NOT NULL OR to_regclass('files.canvas_revisions') IS NOT NULL THEN
        RAISE EXCEPTION 'Хранилище холста дублирует Vaulter';
    END IF;
    FOR r IN SELECT * FROM (VALUES
        ('org.org_invitations', 'org.invitations'), ('org.org_users', 'org.users'),
        ('tasks.tsk_tasks', 'tasks.tasks'), ('tasks.tsk_projects', 'tasks.projects'), ('tasks.sys_wakeups', 'tasks.wakeups'),
        ('crm.crm_deals', 'sales.deals'), ('crm.crm_requests', 'sales.requests'), ('crm.marketing_consents', 'sales.marketing_consents'),
        ('office_ops.cal_events', 'calendar.events'), ('messenger.msg_entity_channels', 'messenger.entity_channels'),
        ('messenger.msg_attachment_intents', 'messenger.attachment_intents'),
        ('notifications.ntf_notifications', 'notifications.notifications'), ('notifications.ntf_preferences', 'notifications.preferences'),
        ('feed.feed_post_meta', 'feed.post_meta'), ('feed.feed_stream_entries', 'feed.stream_entries')
    ) AS pairs(old_name, new_name) LOOP
        v_oid := to_regclass(r.old_name);
        t_oid := to_regclass(r.new_name);
        IF NOT EXISTS (SELECT FROM pg_class WHERE oid = v_oid AND relkind = 'v' AND 'security_invoker=true' = ANY(reloptions))
            OR NOT EXISTS (SELECT FROM pg_class WHERE oid = t_oid AND relkind IN ('r', 'p') AND relrowsecurity AND relforcerowsecurity)
            OR NOT EXISTS (SELECT FROM pg_rewrite w JOIN pg_depend d ON d.objid = w.oid
                WHERE w.ev_class = v_oid AND d.classid = 'pg_rewrite'::regclass AND d.refobjid = t_oid)
            OR EXISTS (SELECT FROM pg_attribute v WHERE v.attrelid = v_oid AND v.attnum > 0 AND NOT v.attisdropped
                AND NOT EXISTS (SELECT FROM pg_attribute t WHERE t.attrelid = t_oid AND NOT t.attisdropped
                    AND t.attname = v.attname AND t.atttypid = v.atttypid AND t.atttypmod = v.atttypmod)) THEN
            RAISE EXCEPTION 'Неверная совместимость % → %', r.old_name, r.new_name;
        END IF;
    END LOOP;
    IF (SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_policy p ON p.polrelid = c.oid AND p.polname IN ('local_select','publication_owner_read','operation_intents_read')
            WHERE n.nspname IN ('tasks','calendar','commerce','sales','files','feed','sites','workflows','crm')
              AND c.relrowsecurity AND c.relforcerowsecurity AND c.relkind = 'r') <> 33 THEN
        RAISE EXCEPTION 'Ожидаются 33 новых отношения с ENABLE + FORCE RLS';
    END IF;
    IF EXISTS (SELECT FROM pg_constraint k JOIN pg_class src ON src.oid = k.conrelid
        JOIN pg_class dst ON dst.oid = k.confrelid WHERE k.contype = 'f' AND src.relnamespace <> dst.relnamespace) THEN
        RAISE EXCEPTION 'Обнаружен физический FK на другую схему';
    END IF;
    IF EXISTS (SELECT FROM pg_attribute WHERE attrelid = 'crm.crm_requests'::regclass
        AND attname IN ('campaign_recipient_id','campaign_click_receipt_id','campaign_attributed_at') AND NOT attisdropped) THEN
        RAISE EXCEPTION 'Изменился набор колонок устаревшего вида requests';
    END IF;
END
$catalog$;

-- Полностью синтетические записи компании A и компании Б.
CREATE TEMP TABLE actors(company_id uuid, actor_id uuid, task_id uuid, pipeline_id uuid,
    stage_id uuid, calendar_id uuid, channel_id uuid, post_id uuid, key_suffix text) ON COMMIT DROP;
INSERT INTO actors VALUES
    ('10000000-0000-7000-8000-000000000001','20000000-0000-7000-8000-000000000001','30000000-0000-7000-8000-000000000001',
     '40000000-0000-7000-8000-000000000001','50000000-0000-7000-8000-000000000001','60000000-0000-7000-8000-000000000001',
     '70000000-0000-7000-8000-000000000001','80000000-0000-7000-8000-000000000001','a'),
    ('10000000-0000-7000-8000-000000000002','20000000-0000-7000-8000-000000000002','30000000-0000-7000-8000-000000000002',
     '40000000-0000-7000-8000-000000000002','50000000-0000-7000-8000-000000000002','60000000-0000-7000-8000-000000000002',
     '70000000-0000-7000-8000-000000000002','80000000-0000-7000-8000-000000000002','b');

INSERT INTO tasks.tasks (id, company_id, title, author_id, assignee_id)
SELECT task_id, company_id, 'Проверка '||key_suffix, actor_id, actor_id FROM actors;
INSERT INTO tasks.task_origins (company_id,task_id,kind,source_space,container_id,item_id,creator_id,operation_id)
SELECT company_id, task_id, 'message', 'messenger', channel_id, uuidv7(), actor_id, uuidv7() FROM actors;
INSERT INTO tasks.result_attempts (company_id,task_id,attempt_no,submitted_by,operation_id,result_text)
SELECT company_id,task_id,1,actor_id,uuidv7(),'Итог работы' FROM actors WHERE key_suffix = 'a';
WITH attempt AS (
    INSERT INTO tasks.result_attempts (company_id,task_id,attempt_no,submitted_by,operation_id)
    SELECT company_id,task_id,1,actor_id,uuidv7() FROM actors WHERE key_suffix = 'b'
    RETURNING company_id,id
)
INSERT INTO tasks.result_files (company_id,attempt_id,node_id,revision_kind,revision_id,ordinal)
SELECT company_id,id,uuidv7(),'file',uuidv7(),1 FROM attempt;
SET CONSTRAINTS tasks.result_attempts_content_check, tasks.result_files_content_check IMMEDIATE;
SET CONSTRAINTS tasks.result_attempts_content_check, tasks.result_files_content_check DEFERRED;
INSERT INTO sales.pipelines (id,company_id,entity_type,code,name)
SELECT pipeline_id,company_id,'both','fixture_'||key_suffix,'Проверка' FROM actors;
INSERT INTO sales.stages (id,company_id,pipeline_id,code,name,semantics,win_probability,default_forecast_category)
SELECT stage_id,company_id,pipeline_id,'fixture_'||key_suffix,'Проверка','open',0,'pipeline' FROM actors;
INSERT INTO sales.deals (company_id,pipeline_id,stage_id,title,owner_id)
SELECT company_id,pipeline_id,stage_id,'Проверка '||key_suffix,actor_id FROM actors;
INSERT INTO calendar.calendars (id,company_id,kind,name,caldav_uri)
SELECT calendar_id,company_id,'company','Проверка','fixture_'||key_suffix FROM actors;
INSERT INTO calendar.events (company_id,calendar_id,ical_uid,timezone)
SELECT company_id,calendar_id,'fixture_'||key_suffix,'UTC' FROM actors;
INSERT INTO messenger.chatom_ent_channels (id,type,created_by_type,created_by_id)
SELECT channel_id,'entity_discussion','user',actor_id::text FROM actors;
INSERT INTO messenger.entity_channels (company_id,entity_type,entity_id,chatom_channel_id)
SELECT company_id,'task',task_id,channel_id FROM actors;
INSERT INTO feed.post_meta (post_id,company_id,surface_kind,surface_target_id,kind,author_id)
SELECT post_id,company_id,'company.feed',company_id,'post',actor_id FROM actors;
INSERT INTO feed.post_subjects (company_id,post_id,subject_company_id,subject_type,subject_id,ordinal)
SELECT company_id,post_id,company_id,'task',task_id,1 FROM actors;
INSERT INTO notifications.notifications (account_id,company_id,source_event_id,latest_source_event_id,recipient_id,category,urgency,payload_json)
SELECT '90000000-0000-7000-8000-000000000001',company_id,uuidv7(),uuidv7(),actor_id,'task','direct_action','{}' FROM actors;
INSERT INTO files.recent_nodes (company_id,actor_id,node_id,opened_at)
SELECT company_id,actor_id,uuidv7(),clock_timestamp() FROM actors;
INSERT INTO files.recent_nodes (company_id,actor_id,node_id,opened_at)
SELECT '10000000-0000-7000-8000-000000000001',actor_id,uuidv7(),clock_timestamp() FROM actors WHERE key_suffix = 'b';

-- Две страницы одного выпуска позволяют проверить привязку формы к точной редакции.
DO $released_form$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    actor uuid := '20000000-0000-7000-8000-000000000001';
    sid uuid;
    p1 uuid;
    p2 uuid;
    rid uuid;
    rp1 uuid;
    f1 uuid;
    f2 uuid;
    digest bytea := decode(repeat('00', 32), 'hex');
BEGIN
    INSERT INTO sites.sites (company_id, hostname, owner_id) VALUES (cid, 'audit.example.test', actor) RETURNING id INTO sid;
    INSERT INTO sites.pages (company_id, site_id, editor_id) VALUES (cid, sid, actor) RETURNING id INTO p1;
    INSERT INTO sites.pages (company_id, site_id, editor_id) VALUES (cid, sid, actor) RETURNING id INTO p2;
    INSERT INTO sites.page_versions (company_id, site_id, page_id, revision_no, title, blocks, digest, schema_version)
    VALUES (cid, sid, p1, 1, 'Главная', '[]', digest, 1), (cid, sid, p2, 1, 'Другая', '[]', digest, 1);
    INSERT INTO sites.releases (company_id, site_id, release_no, manifest_digest, author_id, operation_id)
    VALUES (cid, sid, 1, digest, actor, uuidv7()) RETURNING id INTO rid;
    INSERT INTO sites.store_bindings(company_id,site_id,release_id,store_id,price_channel_id,fulfillment_ref,configuration)
    VALUES (cid,sid,rid,uuidv7(),uuidv7(),'fixture','{"deliveryMethods":["pickup"],"paymentRestrictions":{"payerTypes":["individual"]}}');
    INSERT INTO sites.release_pages (company_id, site_id, release_id, path, page_id, revision_no)
    VALUES (cid, sid, rid, '/', p1, 1) RETURNING id INTO rp1;
    INSERT INTO sites.form_versions (company_id, site_id, page_id, revision_no, block_key, mapping)
    VALUES (cid, sid, p1, 1, 'form', '{}') RETURNING id INTO f1;
    INSERT INTO sites.form_versions (company_id, site_id, page_id, revision_no, block_key, mapping)
    VALUES (cid, sid, p2, 1, 'form', '{}') RETURNING id INTO f2;
    BEGIN
        INSERT INTO sites.submissions (company_id, site_id, release_id, release_page_id, page_id,
            revision_no, form_version_id, operation_id, payload_digest)
        VALUES (cid, sid, rid, rp1, p1, 1, f2, uuidv7(), digest);
        RAISE EXCEPTION 'Допущена форма другой страницы';
    EXCEPTION WHEN foreign_key_violation THEN NULL;
    END;
    INSERT INTO sites.submissions (company_id, site_id, release_id, release_page_id, page_id,
        revision_no, form_version_id, operation_id, payload_digest)
    VALUES (cid, sid, rid, rp1, p1, 1, f1, uuidv7(), digest);
END
$released_form$;

DO $constraints$
BEGIN
    BEGIN
        INSERT INTO tasks.result_attempts (company_id,task_id,attempt_no,submitted_by,operation_id)
        SELECT company_id,task_id,2,actor_id,uuidv7() FROM actors WHERE key_suffix='a';
        RAISE EXCEPTION 'Допущена вторая pending-попытка';
    EXCEPTION WHEN unique_violation THEN NULL;
    END;
    BEGIN
        INSERT INTO tasks.result_attempts (company_id,task_id,attempt_no,submitted_by,operation_id)
        SELECT a.company_id,b.task_id,2,a.actor_id,uuidv7() FROM actors a,actors b WHERE a.key_suffix='a' AND b.key_suffix='b';
        RAISE EXCEPTION 'Допущен FK между компаниями';
    EXCEPTION WHEN foreign_key_violation THEN NULL;
    END;
    BEGIN
        UPDATE tasks.result_attempts SET result_url = 'https://example.test/dual' WHERE result_text IS NOT NULL;
        RAISE EXCEPTION 'Допущены одновременно текст и URL';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    BEGIN
        INSERT INTO tasks.result_files(company_id,attempt_id,node_id,revision_kind,revision_id,ordinal)
        SELECT company_id,id,uuidv7(),'file',uuidv7(),1 FROM tasks.result_attempts WHERE result_text IS NOT NULL;
        SET CONSTRAINTS tasks.result_files_content_check IMMEDIATE;
        RAISE EXCEPTION 'Допущены одновременно текст и файл';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    BEGIN
        UPDATE tasks.result_attempts SET result_text = ' ' WHERE result_text IS NOT NULL;
        RAISE EXCEPTION 'Допущен пустой текст';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    BEGIN
        UPDATE tasks.result_attempts SET result_text = repeat('ж', 8193) WHERE result_text IS NOT NULL;
        RAISE EXCEPTION 'Допущен результат больше 16 КиБ';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    BEGIN
        UPDATE tasks.result_attempts SET result_url = 'https://user@example.com/result' WHERE result_text IS NOT NULL;
        RAISE EXCEPTION 'Допущен userinfo в URL';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    BEGIN
        UPDATE tasks.result_attempts SET result_url = 'http://example.com/result' WHERE result_text IS NOT NULL;
        RAISE EXCEPTION 'Допущен HTTP в URL';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    BEGIN
        UPDATE tasks.result_attempts SET result_url = 'https://example.com/' || repeat('x', 2049) WHERE result_text IS NOT NULL;
        RAISE EXCEPTION 'Допущена ссылка больше 2048 байт';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    BEGIN
        UPDATE tasks.result_attempts SET result_text = NULL WHERE result_text IS NOT NULL;
        SET CONSTRAINTS tasks.result_attempts_content_check, tasks.result_files_content_check IMMEDIATE;
        RAISE EXCEPTION 'Допущена попытка без содержания';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    UPDATE tasks.result_attempts SET result_text = NULL, result_url = 'https://example.com/result?q=one&ref=two'
    WHERE result_text IS NOT NULL;
    SET CONSTRAINTS tasks.result_attempts_content_check, tasks.result_files_content_check IMMEDIATE;
END
$constraints$;

SET LOCAL flexcrm.account_id = '90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_company_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.visible_company_ids = '{10000000-0000-7000-8000-000000000001}';
SET LOCAL flexcrm.company_mode = 'company';
SET LOCAL flexcrm.actor_id = '20000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_role_id = '90000000-0000-7000-8000-000000000002';
SET LOCAL vaulter.tenant_id = '10000000-0000-7000-8000-000000000001';

SET LOCAL ROLE crm_core_runtime;
DO $crm$
BEGIN
    IF (SELECT count(*) FROM tasks.tsk_tasks) <> 1 OR (SELECT count(*) FROM tasks.tasks) <> 1
    OR (SELECT count(*) FROM crm.crm_deals) <> 1 OR (SELECT count(*) FROM sales.deals) <> 1
    OR (SELECT count(*) FROM office_ops.cal_events) <> 1 OR (SELECT count(*) FROM calendar.events) <> 1
    OR (SELECT count(*) FROM tasks.task_origins) <> 1 OR (SELECT count(*) FROM tasks.result_attempts) <> 1 THEN
        RAISE EXCEPTION 'CRM: одна из двух компаний должна быть видна через таблицу и совместимый вид';
    END IF;
END
$crm$;
SET LOCAL flexcrm.company_id = '10000000-0000-7000-8000-000000000002';
SET LOCAL flexcrm.active_company_id = '10000000-0000-7000-8000-000000000002';
SET LOCAL flexcrm.visible_company_ids = '{10000000-0000-7000-8000-000000000002}';
SET LOCAL flexcrm.actor_id = '20000000-0000-7000-8000-000000000002';
DO $attached_result$
BEGIN
    UPDATE tasks.result_attempts SET version = version + 1 WHERE result_text IS NULL AND result_url IS NULL;
    IF NOT FOUND THEN RAISE EXCEPTION 'Runtime не видит результат с закреплённой ревизией'; END IF;
END
$attached_result$;
SET CONSTRAINTS tasks.result_attempts_content_check, tasks.result_files_content_check IMMEDIATE;
RESET ROLE;
SET LOCAL flexcrm.company_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_company_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.visible_company_ids = '{10000000-0000-7000-8000-000000000001}';
SET LOCAL flexcrm.actor_id = '20000000-0000-7000-8000-000000000001';

SET LOCAL ROLE messenger_runtime;
DO $messenger$
BEGIN
    IF (SELECT count(*) FROM messenger.msg_entity_channels) <> 1 OR (SELECT count(*) FROM messenger.entity_channels) <> 1
    OR (SELECT count(*) FROM notifications.ntf_notifications) <> 1 OR (SELECT count(*) FROM notifications.notifications) <> 1 THEN
        RAISE EXCEPTION 'Messenger/Notifications: неверна выдача канала или уведомления';
    END IF;
END
$messenger$;
RESET ROLE;

SET LOCAL ROLE feed_runtime;
DO $feed$
BEGIN
    IF (SELECT count(*) FROM feed.feed_post_meta) <> 1 OR (SELECT count(*) FROM feed.post_meta) <> 1
    OR (SELECT count(*) FROM feed.post_subjects) <> 1 THEN
        RAISE EXCEPTION 'Feed: неверна выдача поста или ссылки';
    END IF;
END
$feed$;
RESET ROLE;

SET LOCAL ROLE office_files_runtime;
DO $files$
BEGIN
    IF (SELECT count(*) FROM files.recent_nodes) <> 1 THEN
        RAISE EXCEPTION 'Recent: выдача нарушила компанию или владельца';
    END IF;
    BEGIN
        UPDATE files.recent_nodes SET actor_id = '20000000-0000-7000-8000-000000000002';
        RAISE EXCEPTION 'Recent: допущена смена владельца через UPDATE';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
END
$files$;
SET LOCAL flexcrm.account_id = '';
DO $missing_context$
BEGIN
    IF EXISTS (SELECT FROM files.recent_nodes) THEN
        RAISE EXCEPTION 'Recent: данные видны при отсутствующем контексте';
    END IF;
END
$missing_context$;
RESET ROLE;

\ir verify-review.sql
ROLLBACK;
\echo Проверены 15 совместимых представлений, 6 представлений под runtime, 33 RLS-таблицы, ссылки и обязательный результат на двух компаниях.
