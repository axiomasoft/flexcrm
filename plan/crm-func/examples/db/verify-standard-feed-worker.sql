\set ON_ERROR_STOP on
\set sockit_digest sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
BEGIN;
\ir verify-standard-feed-context.sql
SELECT id AS intent_id,lease_token AS token,fencing_token AS fence
FROM feed.claim_publication_intent_v1(60) WHERE post_id=:'command_key'::uuid \gset
SELECT set_config('feed.publication_intent_id',:'intent_id',true) AS tx_id,
    set_config('feed.publication_lease_token',:'token',true) AS tx_token,
    set_config('feed.publication_fence',:'fence',true) AS tx_fence,
    set_config('feed.publication_surface',:'surface',true) AS tx_surface,
    set_config('feed.publication_target_id',:'target',true) AS tx_target,
    set_config('feed.publication_input_digest',repeat('12',32),true) AS tx_input,
    set_config('feed.publication_sockit_digest',:'sockit_digest',true) AS tx_digest,
    set_config('feed.publication_package_post_id',:'package_post',true) AS tx_package \gset
\if :department
SELECT id AS department_slot FROM feed.sck_surface_instances
WHERE host_type='department' AND host_key=:'native_target' FOR UPDATE NOWAIT \gset
\endif
-- Имитируем нативный INSERT-заполнитель, persist SocKit и UPDATE подтверждённой квитанции.
INSERT INTO feed.sck_receipts(id,namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context)
VALUES(uuidv7(),'90000000-0000-7000-8000-000000000001/flexcrm.social/feed.posts/posts.create',:'command_key',:'sockit_digest',
    'service:feed-publisher','service','user:20000000-0000-7000-8000-000000000001',
    jsonb_build_object('surface',jsonb_build_object('host',:'owner_kind'||':'||:'native_target'))::text)
ON CONFLICT(namespace,command_key) DO NOTHING RETURNING id AS receipt_id \gset
INSERT INTO feed.sck_posts (id,installation,panel,host_type,host_key,surface_kind,surface_digest,surface_incarnation,
    author_ref,audience,media_refs,body,revision,privacy_revision,consent_generation,safety_generation,
    content_state,publication_state,visibility,created_at,updated_at)
VALUES (:'package_post','90000000-0000-7000-8000-000000000001','flexcrm.social',:'owner_kind',:'native_target',:'package_kind',
    repeat('a',64),1,'service:feed-publisher','{}','[]','Fixture',1,1,1,1,'retained','published','visible',
    clock_timestamp(),clock_timestamp());
INSERT INTO feed.sck_post_revisions(id,post_id,revision,actor_ref,action,publication_state,visibility,audience,
    privacy_revision,body,media_refs,created_at)
VALUES (uuidv7(),:'package_post',1,'service:feed-publisher','create','published','visible','{}',1,'Fixture','[]',clock_timestamp());
\if :department
INSERT INTO feed.sck_outbox (id,event_id,installation,panel,kind,host_type,host_key,incarnation,source_generation,digest,envelope,deliveries)
VALUES (uuidv7(),uuidv7(),'90000000-0000-7000-8000-000000000001','flexcrm.social',:'package_kind',
    :'owner_kind',:'native_target',1,'fixture','sha256:'||repeat('4',64),'{}','{}');
\endif
UPDATE feed.sck_receipts SET outcome='confirmed',resource=jsonb_build_object('panel','flexcrm.social','kind','post','id',:'package_post'),
    revision=1 WHERE id=:'receipt_id' RETURNING id AS confirmed_receipt \gset
COMMIT;

BEGIN;
\ir verify-standard-feed-context.sql
SELECT set_config('feed.publication_intent_id',:'intent_id',true) AS tx_id,
    set_config('feed.publication_lease_token',:'token',true) AS tx_token,
    set_config('feed.publication_fence',:'fence',true) AS tx_fence,
    set_config('feed.publication_surface',:'surface',true) AS tx_surface,
    set_config('feed.publication_target_id',:'target',true) AS tx_target,
    set_config('feed.publication_input_digest',repeat('12',32),true) AS tx_input,
    set_config('feed.publication_sockit_digest',:'sockit_digest',true) AS tx_digest,
    set_config('feed.publication_package_post_id',:'package_post',true) AS tx_package \gset
DO $guard$
DECLARE
    original_digest text := current_setting('feed.publication_sockit_digest');
    aid uuid := '90000000-0000-7000-8000-000000000001';
    cid uuid := '10000000-0000-7000-8000-000000000001';
    actor uuid := '20000000-0000-7000-8000-000000000001';
    post uuid;
    acknowledged_revision bigint;
    c record;
BEGIN
    SELECT * INTO STRICT c FROM feed.active_publication_tx_v1();
    post := c.post_id;
    IF feed.complete_publication_intent_v1(current_setting('feed.publication_intent_id')::uuid,
        current_setting('feed.publication_lease_token')::uuid,current_setting('feed.publication_fence')::bigint,
        'published',current_setting('feed.publication_package_post_id')::uuid,NULL) THEN
        RAISE EXCEPTION 'Завершение до host commit прошло';
    END IF;
    SELECT r.revision INTO acknowledged_revision FROM feed.sck_receipts r
    WHERE namespace=c.account_id::text||'/flexcrm.social/feed.posts/posts.create'
        AND command_key=post::text AND outcome='confirmed' FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'ReceiptLedger не находит подтверждённую квитанцию при SELECT FOR UPDATE';
    END IF;
    IF NOT EXISTS (SELECT FROM feed.sck_post_revisions
        WHERE post_id=current_setting('feed.publication_package_post_id')::uuid
            AND revision=acknowledged_revision AND publication_state='published' AND visibility='visible') THEN
        RAISE EXCEPTION 'Posts::result не прочитал точную ревизию после package commit: %', c.surface;
    END IF;
    BEGIN
        UPDATE feed.sck_receipts SET outcome='rejected',resource=NULL,revision=NULL,problem='fixture_wrong'
        WHERE command_key=post::text;
        RAISE EXCEPTION 'Worker не встретил запрет terminal UPDATE';
    EXCEPTION WHEN insufficient_privilege THEN
        IF SQLERRM <> 'publication_receipt_terminal' THEN RAISE; END IF;
    END;
    PERFORM set_config('feed.publication_sockit_digest','sha256:'||repeat('b',64),true);
    IF c.surface='dept.feed' AND EXISTS (SELECT FROM feed.sck_post_revisions
        WHERE post_id=current_setting('feed.publication_package_post_id')::uuid AND revision=acknowledged_revision) THEN
        RAISE EXCEPTION 'Ревизия отдела раскрылась без точной квитанции';
    END IF;
    BEGIN
        INSERT INTO feed.post_meta(post_id,company_id,surface_kind,surface_target_id,kind,author_id)
        VALUES (post,c.company_id,c.surface,c.target,'post',actor);
        RAISE EXCEPTION 'Допущена квитанция с другим SocKit digest';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    PERFORM set_config('feed.publication_sockit_digest',original_digest,true);
    BEGIN
        INSERT INTO feed.post_meta(post_id,company_id,surface_kind,surface_target_id,kind,author_id)
        VALUES (post,CASE WHEN c.company_id IS NULL THEN cid END,CASE WHEN c.company_id IS NULL THEN 'company.feed' ELSE 'holding.feed' END,
            CASE WHEN c.company_id IS NULL THEN cid ELSE aid END,'post',actor);
        RAISE EXCEPTION 'Намерение использовано на чужой поверхности';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    IF c.surface='dept.feed' THEN
        BEGIN
            INSERT INTO feed.post_meta(post_id,company_id,surface_kind,surface_target_id,dept_path,kind,author_id)
            VALUES (post,c.company_id,c.surface,c.target,'different.department'::ext.ltree,'post',actor);
            RAISE EXCEPTION 'Отдел получил несвязанный ltree';
        EXCEPTION WHEN insufficient_privilege THEN NULL;
        END;
    END IF;
    IF c.surface='group.feed' THEN
        BEGIN
            UPDATE feed.sck_group_members SET state='left' WHERE group_id=c.target AND actor_ref='user:'||actor::text;
            IF NOT FOUND THEN RAISE EXCEPTION 'Фикстура не нашла исходного участника группы'; END IF;
            BEGIN
                INSERT INTO feed.post_meta(post_id,company_id,surface_kind,surface_target_id,group_id,kind,author_id)
                VALUES (post,c.company_id,c.surface,c.target,c.target,'post',actor);
                RAISE EXCEPTION 'Отозванное членство допустило host post';
            EXCEPTION WHEN insufficient_privilege THEN NULL;
            END;
            RAISE EXCEPTION 'Вернуть членство для положительного сценария' USING ERRCODE='P0002';
        EXCEPTION WHEN no_data_found THEN NULL;
        END;
    END IF;
END
$guard$;
INSERT INTO feed.post_meta (post_id,company_id,surface_kind,surface_target_id,group_id,dept_path,kind,requires_ack,author_id)
SELECT post_id,company_id,surface,target,NULLIF(:'group_id','')::uuid,department_path,:'kind',:'requires_ack'::boolean,actor_id
FROM feed.active_publication_tx_v1();
INSERT INTO feed.announcement_targets (post_id,company_id,user_id,applicable_to_new_hires,next_reminder_at)
SELECT p.post_id,p.company_id,a.user_id,p.applicable_to_new_hires,p.published_at+interval '24 hours'
FROM feed.post_meta p CROSS JOIN LATERAL feed.feed_announcement_audience_v1(p.post_id) a
WHERE p.post_id=:'command_key' AND p.requires_ack;
INSERT INTO feed.stream_entries (post_id,company_id,surface_kind,group_id,dept_path,kind,requires_ack,author_id,title,published_at)
SELECT post_id,company_id,surface_kind,group_id,dept_path,kind,requires_ack,author_id,'Scoped publication',published_at
FROM feed.post_meta WHERE post_id=:'command_key';
INSERT INTO feed.backend_bindings (entity_kind,canonical_id,driver,company_id,external_id)
SELECT 'post',post_id,'sockit',company_id,:'package_post' FROM feed.active_publication_tx_v1();
INSERT INTO feed.post_subjects (company_id,post_id,subject_company_id,subject_type,subject_id,ordinal)
SELECT company_id,post_id,'10000000-0000-7000-8000-000000000001','task',uuidv7(),1
FROM feed.active_publication_tx_v1();
SELECT integration.publish_event_v1(:'event_id','feed','intra_account','soc.post.published','soc:post:'||post_id::text,1,
    account_id,company_id,CASE WHEN company_id IS NULL THEN 'account' ELSE 'company' END,
    COALESCE(company_id,account_id)::text,'human',actor_id,'30000000-0000-7000-8000-000000000001',1,
    jsonb_build_object('post_id',post_id),'jcs-sha256-v1:'||encode(sha256(convert_to(format('{"post_id":"%s"}',post_id),'UTF8')),'hex'),'00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-00',
    NULL,NULL,clock_timestamp(),'{}',ARRAY['events_audit'],1) AS event_at
FROM feed.active_publication_tx_v1() \gset
DO $finish$
BEGIN
    IF NOT feed.complete_publication_intent_v1(current_setting('feed.publication_intent_id')::uuid,
        current_setting('feed.publication_lease_token')::uuid,current_setting('feed.publication_fence')::bigint,
        'published',current_setting('feed.publication_package_post_id')::uuid,NULL) THEN
        RAISE EXCEPTION 'Worker не завершил подтверждённую публикацию';
    END IF;
END
$finish$;
COMMIT;
\echo Подтверждены делегированная квитанция и host commit поверхности :surface
