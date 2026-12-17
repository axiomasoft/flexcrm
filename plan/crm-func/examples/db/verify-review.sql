-- Дополнительные синтетические сценарии независимого ревью, выполняются внутри verify.sql.
SET LOCAL flexcrm.account_id = '90000000-0000-7000-8000-000000000001';
INSERT INTO org.companies (id,label,kind,name,path)
SELECT company_id, 'c_'||replace(company_id::text,'-',''), 'legal_entity', 'Компания '||key_suffix,
    CAST('c_'||replace(company_id::text,'-','') AS ext.ltree) FROM actors;
INSERT INTO org.users (id,email,full_name,seat_allocation_ref)
VALUES ('a0000000-0000-7000-8000-000000000001','member@example.test','Участник',
        'a0000000-0000-7000-8000-000000000002');
INSERT INTO org.company_members (company_id,user_id)
SELECT company_id,'a0000000-0000-7000-8000-000000000001' FROM actors;
INSERT INTO access.epoch_fence (company_id,principal_type,principal_id)
SELECT company_id,'user','a0000000-0000-7000-8000-000000000001' FROM actors;
-- Штамп клона повторяет штатную форму tenant_data, всё остаётся в синтетической транзакции.
UPDATE public.tenant_binding SET resource_ref='account:90000000-0000-7000-8000-000000000001',
    incarnation='09000000-0000-7000-8000-000000000002', recovery_generation=repeat('a',32) WHERE singleton;
INSERT INTO access.epoch_fence (company_id,principal_type,principal_id)
SELECT company_id,'user',actor_id FROM actors;
SET LOCAL SESSION AUTHORIZATION crm_core_runtime;
DO $ordinary_member$
BEGIN
    BEGIN
        PERFORM FROM org.remove_company_member_v1('10000000-0000-7000-8000-000000000001',
            'a0000000-0000-7000-8000-000000000001',1,'09000000-0000-7000-8000-000000000002',repeat('a',32));
        RAISE EXCEPTION 'Runtime смог снять членство используя только GUC';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
END
$ordinary_member$;
RESET SESSION AUTHORIZATION;
SET LOCAL SESSION AUTHORIZATION crm_core_worker;
DO $first_membership$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    uid uuid := 'a0000000-0000-7000-8000-000000000001';
    incarnation text := '09000000-0000-7000-8000-000000000002';
    outcome record;
BEGIN
    BEGIN
        PERFORM FROM org.remove_company_member_v1('10000000-0000-7000-8000-000000000002', uid, 1, incarnation, repeat('a',32));
        RAISE EXCEPTION 'Worker смог снять членство другой компании';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    BEGIN
        PERFORM FROM org.remove_company_member_v1(cid,uid,1,incarnation,repeat('b',32));
        RAISE EXCEPTION 'Worker использовал неверный tenant binding';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    BEGIN
        PERFORM FROM org.remove_company_member_v1(cid,uid,2,incarnation,repeat('a',32));
        RAISE EXCEPTION 'Worker использовал прошлое решение роли';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    SELECT * INTO STRICT outcome FROM org.remove_company_member_v1(cid,uid,1,incarnation,repeat('a',32));
    IF NOT outcome.membership_closed OR outcome.account_revoked OR outcome.seat_allocation_ref IS NOT NULL THEN
        RAISE EXCEPTION 'Первое снятие членства ошибочно формирует аккаунтный отзыв';
    END IF;
    UPDATE access.epoch_fence SET access_epoch = access_epoch + 1, org_scope_epoch = org_scope_epoch + 1
    WHERE company_id = cid AND principal_type = 'user' AND principal_id = uid;
    IF NOT FOUND THEN RAISE EXCEPTION 'Не обновлена эпоха компании'; END IF;
END
$first_membership$;
RESET SESSION AUTHORIZATION;
DO $inspect_first$
BEGIN
    IF NOT EXISTS (SELECT FROM org.company_members WHERE company_id='10000000-0000-7000-8000-000000000002' AND deleted_at IS NULL)
        OR NOT EXISTS (SELECT FROM org.users WHERE id='a0000000-0000-7000-8000-000000000001' AND status='active' AND seat_state='active')
        OR NOT EXISTS (SELECT FROM access.epoch_fence WHERE company_id='10000000-0000-7000-8000-000000000002' AND access_epoch=1 AND org_scope_epoch=1) THEN
        RAISE EXCEPTION 'Первое снятие изменило чужое членство, квоту или эпоху Б';
    END IF;
END
$inspect_first$;
SET LOCAL flexcrm.company_id = '10000000-0000-7000-8000-000000000002';
SET LOCAL flexcrm.active_company_id = '10000000-0000-7000-8000-000000000002';
SET LOCAL flexcrm.visible_company_ids = '{10000000-0000-7000-8000-000000000002}';
SET LOCAL flexcrm.actor_id = '20000000-0000-7000-8000-000000000002';
SET LOCAL SESSION AUTHORIZATION crm_core_worker;
DO $last_membership$
DECLARE outcome record;
BEGIN
    SELECT * INTO STRICT outcome FROM org.remove_company_member_v1('10000000-0000-7000-8000-000000000002',
        'a0000000-0000-7000-8000-000000000001',1,'09000000-0000-7000-8000-000000000002',repeat('a',32));
    IF NOT outcome.membership_closed OR NOT outcome.account_revoked OR outcome.revocation_epoch <> 1
        OR outcome.seat_allocation_ref IS DISTINCT FROM 'a0000000-0000-7000-8000-000000000002'::uuid THEN
        RAISE EXCEPTION 'Последнее снятие не сформировало точную команду аккаунтного отзыва';
    END IF;
    BEGIN
        PERFORM FROM org.remove_company_member_v1('10000000-0000-7000-8000-000000000002',
            'a0000000-0000-7000-8000-000000000001',1,'09000000-0000-7000-8000-000000000002',repeat('a',32));
        RAISE EXCEPTION 'Повтор без квитанции повторно снял членство';
    EXCEPTION WHEN no_data_found THEN NULL;
    END;
END
$last_membership$;
RESET SESSION AUTHORIZATION;
SET LOCAL flexcrm.actor_id = '20000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_company_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.visible_company_ids = '{10000000-0000-7000-8000-000000000001}';

-- Liveness владельца берётся из scoped Access grant, а не глобального флага профиля.
INSERT INTO org.users(id,email,full_name) VALUES
    ('a0000000-0000-7000-8000-000000000003','owner-a@example.test','Владелец A'),
    ('a0000000-0000-7000-8000-000000000004','owner-b@example.test','Владелец Б');
INSERT INTO org.company_members(company_id,user_id) VALUES
    ('10000000-0000-7000-8000-000000000001','a0000000-0000-7000-8000-000000000003'),
    ('10000000-0000-7000-8000-000000000002','a0000000-0000-7000-8000-000000000004');
INSERT INTO access.roles(id,account_id,code,name,is_system,azguard_panel)
VALUES ('a0000000-0000-7000-8000-000000000005','90000000-0000-7000-8000-000000000001','company_owner','Владелец',true,'crm');
INSERT INTO access.user_role_assignments(company_id,principal_type,principal_id,role_id)
VALUES ('10000000-0000-7000-8000-000000000001','user','a0000000-0000-7000-8000-000000000003','a0000000-0000-7000-8000-000000000005'),
       ('10000000-0000-7000-8000-000000000002','user','a0000000-0000-7000-8000-000000000004','a0000000-0000-7000-8000-000000000005');
SET LOCAL SESSION AUTHORIZATION crm_core_worker;
DO $company_owner_guard$
BEGIN
    BEGIN
        PERFORM FROM org.remove_company_member_v1('10000000-0000-7000-8000-000000000001',
            'a0000000-0000-7000-8000-000000000003',1,'09000000-0000-7000-8000-000000000002',repeat('a',32));
        RAISE EXCEPTION 'Последний локальный владелец снят';
    EXCEPTION WHEN raise_exception THEN
        IF SQLERRM <> 'lockout_prevented.last_company_owner' THEN RAISE; END IF;
    END;
END
$company_owner_guard$;
RESET SESSION AUTHORIZATION;

-- Межкомпанейский FK entity attachment и ограничения ветвей scope.
DO $attachment_branch$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    ent uuid := '70000000-0000-7000-8000-000000000001';
    actor uuid := '20000000-0000-7000-8000-000000000001';
BEGIN
    BEGIN
        INSERT INTO messenger.attachment_intents (id,company_id,entity_channel_id,message_id,actor_id,sha256,mime,size_bytes,is_voice,state,node_id,link_mode)
        VALUES (uuidv7(),cid,'70000000-0000-7000-8000-000000000002',uuidv7(),actor,repeat('0',64),'text/plain',1,false,'uncertain',uuidv7(),'live');
        RAISE EXCEPTION 'Entity attachment принят для чужого канала';
    EXCEPTION WHEN foreign_key_violation THEN NULL;
    END;
    BEGIN
        INSERT INTO messenger.attachment_intents (id,company_id,entity_channel_id,message_id,actor_id,sha256,mime,size_bytes,is_voice,state,node_id,link_mode)
        VALUES (uuidv7(),cid,ent,uuidv7(),actor,repeat('0',64),'text/plain',1,false,'uncertain',uuidv7(),'pin');
        RAISE EXCEPTION 'Закреплённая ссылка принята без ревизии';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
END
$attachment_branch$;

INSERT INTO messenger.chatom_ent_messages(id,channel_id,position,position_source,sender_type,sender_id,type,status)
VALUES ('c0000000-0000-7000-8000-000000000001','70000000-0000-7000-8000-000000000001',1,'commit','user',
    '20000000-0000-7000-8000-000000000001','text','sent');
SET LOCAL ROLE messenger_runtime;
SET LOCAL messenger.entity_attachment_channel = '70000000-0000-7000-8000-000000000001';
INSERT INTO messenger.attachment_intents(id,company_id,entity_channel_id,message_id,actor_id,sha256,mime,size_bytes,is_voice,state,node_id,link_mode)
VALUES ('c0000000-0000-7000-8000-000000000002','10000000-0000-7000-8000-000000000001','70000000-0000-7000-8000-000000000001',
    'c0000000-0000-7000-8000-000000000001','20000000-0000-7000-8000-000000000001',repeat('0',64),'text/plain',1,false,
    'uncertain',uuidv7(),'live');
DO $attachment_scope$
BEGIN
    IF NOT EXISTS (SELECT FROM messenger.attachment_intents WHERE id='c0000000-0000-7000-8000-000000000002') THEN
        RAISE EXCEPTION 'Проверенная entity привязка недоступна автору';
    END IF;
    PERFORM set_config('messenger.entity_attachment_channel','',true);
    IF EXISTS (SELECT FROM messenger.attachment_intents WHERE id='c0000000-0000-7000-8000-000000000002') THEN
        RAISE EXCEPTION 'Привязка видна без проверенного entity scope';
    END IF;
END
$attachment_scope$;
RESET ROLE;

-- Абсолютный сигнал можно сохранить без источника и события, относительному нужен источник.
SET LOCAL ROLE crm_core_runtime;
DO $reminder_scope$
DECLARE reminder_id uuid;
BEGIN
    INSERT INTO calendar.personal_reminders (company_id,owner_id,fire_at,tzid,operation_id)
    VALUES ('10000000-0000-7000-8000-000000000001','20000000-0000-7000-8000-000000000001',
        clock_timestamp()+interval '1 hour','UTC',uuidv7()) RETURNING id INTO reminder_id;
    BEGIN
        UPDATE calendar.personal_reminders SET offset_minutes = 15 WHERE id = reminder_id;
        RAISE EXCEPTION 'Относительный сигнал сохранён без источника';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    UPDATE calendar.personal_reminders SET state = 'cancelled', cancelled_at = clock_timestamp(), version = version + 1
    WHERE id = reminder_id AND version = 1;
    IF NOT FOUND THEN RAISE EXCEPTION 'Не прошла отмена по CAS'; END IF;
END
$reminder_scope$;
RESET ROLE;

-- Runtime сохраняет только черновик, worker продолжает тот же перевод до приёма.
SET LOCAL ROLE crm_core_runtime;
INSERT INTO commerce.stock_documents (company_id,id,store_id,source_location_id,target_location_id,number,kind,occurred_at,operation_id)
VALUES ('10000000-0000-7000-8000-000000000001','b0000000-0000-7000-8000-000000000001',uuidv7(),uuidv7(),uuidv7(),
    'F72-fixture','transfer',clock_timestamp(),uuidv7());
DO $runtime_stock$
BEGIN
    BEGIN
        UPDATE commerce.stock_documents SET state='posting' WHERE number='F72-fixture';
        RAISE EXCEPTION 'Runtime установил состояние проведения';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
END
$runtime_stock$;
RESET ROLE;
SET LOCAL ROLE crm_core_worker;
UPDATE commerce.stock_documents SET state='in_transit', dispatch_state='confirmed', dispatch_operation_id=uuidv7(),
    dispatched_at=clock_timestamp() WHERE number='F72-fixture';
UPDATE commerce.stock_documents SET receive_state='uncertain', receive_operation_id=uuidv7() WHERE number='F72-fixture';
DO $stock_worker$
BEGIN
    IF NOT EXISTS (SELECT FROM commerce.stock_documents WHERE number='F72-fixture' AND state='in_transit' AND receive_state='uncertain') THEN
        RAISE EXCEPTION 'Отказ приёма скрыл перевод в пути';
    END IF;
END
$stock_worker$;
RESET ROLE;

-- RLS нескольких ролей, immutable segment, точная принадлежность click receipt.
DO $campaign_scope$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    actor uuid := '20000000-0000-7000-8000-000000000001';
    segment uuid := uuidv7();
    campaign uuid;
    run uuid;
    recipient1 uuid;
    recipient2 uuid;
    click1 uuid;
    eid uuid := uuidv7();
    digest bytea := decode(repeat('00',32),'hex');
    pipeline uuid := '40000000-0000-7000-8000-000000000001';
    stage uuid := '50000000-0000-7000-8000-000000000001';
BEGIN
    INSERT INTO sales.segments(company_id,id,name,owner_id,mode,rule_version)
    VALUES (cid,segment,'Состав I',actor,'static',1),(cid,segment,'Состав II',actor,'static',2);
    BEGIN
        INSERT INTO sales.campaigns(company_id,name,segment_id,segment_version,owner_id,list_id,channel,purpose)
        VALUES (cid,'Wrong version',segment,3,actor,uuidv7(),'email','marketing');
        RAISE EXCEPTION 'Кампания приняла отсутствующую ревизию';
    EXCEPTION WHEN foreign_key_violation THEN NULL;
    END;
    INSERT INTO sales.campaigns(company_id,name,segment_id,segment_version,owner_id,list_id,channel,purpose)
    VALUES (cid,'Выпуск I',segment,1,actor,uuidv7(),'email','marketing') RETURNING id INTO campaign;
    INSERT INTO sales.campaign_runs(company_id,campaign_id,segment_id,segment_version,snapshot,snapshot_digest,
        destination_key_version,scheduled_at,operation_id)
    VALUES (cid,campaign,segment,1,'{}',digest,1,clock_timestamp(),uuidv7()) RETURNING id INTO run;
    INSERT INTO sales.campaign_recipients(company_id,run_id,recipient_id,destination_key)
    VALUES (cid,run,uuidv7(),digest) RETURNING id INTO recipient1;
    INSERT INTO sales.campaign_recipients(company_id,run_id,recipient_id,destination_key)
    VALUES (cid,run,uuidv7(),decode(repeat('01',32),'hex')) RETURNING id INTO recipient2;
    INSERT INTO sales.campaign_click_receipts(company_id,campaign_recipient_id,simulator_event_id,occurred_at)
    VALUES (cid,recipient1,eid,clock_timestamp()) RETURNING id INTO click1;
    BEGIN
        INSERT INTO sales.campaign_click_receipts(company_id,campaign_recipient_id,simulator_event_id,occurred_at)
        VALUES (cid,recipient1,eid,clock_timestamp());
        RAISE EXCEPTION 'Повтор квитанции не отклонён';
    EXCEPTION WHEN unique_violation THEN NULL;
    END;
    BEGIN
        INSERT INTO sales.requests(company_id,pipeline_id,stage_id,intake_channel,subject,
            campaign_recipient_id,campaign_click_receipt_id,campaign_attributed_at)
        VALUES (cid,pipeline,stage,'fixture','Ошибочная квитанция',recipient2,click1,clock_timestamp());
        RAISE EXCEPTION 'Обращение приняло чужую квитанцию';
    EXCEPTION WHEN foreign_key_violation THEN NULL;
    END;
    INSERT INTO sales.requests(company_id,pipeline_id,stage_id,intake_channel,subject,
        campaign_recipient_id,campaign_click_receipt_id,campaign_attributed_at)
    VALUES (cid,pipeline,stage,'fixture','Подтверждённая квитанция',recipient1,click1,clock_timestamp());
END
$campaign_scope$;
SET LOCAL ROLE crm_core_worker;
DO $candidate_worker$
BEGIN
    IF (SELECT count(*) FROM sales.segments) <> 2 THEN RAISE EXCEPTION 'Scheduler не читает immutable ревизии'; END IF;
END
$candidate_worker$;
RESET ROLE;
SET LOCAL ROLE crm_core_runtime;
DO $candidate_staff$
BEGIN
    IF (SELECT count(*) FROM sales.campaign_runs) <> 1 OR (SELECT count(*) FROM sales.campaign_recipients) <> 2
        OR (SELECT count(*) FROM sales.campaign_click_receipts) <> 1 THEN
        RAISE EXCEPTION 'Staff не видит журнал и допущенные проекции';
    END IF;
    BEGIN
        UPDATE sales.segments SET name = 'История изменена';
        RAISE EXCEPTION 'Разрешено переписать прошлую ревизию';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
END
$candidate_staff$;
RESET ROLE;
-- F9.2 допускает pending до F9.6. Черновик кадровика материализует оба FK вместе.
DO $signing$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    actor uuid := '20000000-0000-7000-8000-000000000001';
    sid uuid := uuidv7();
    def uuid;
    revision uuid;
    instance uuid;
    env uuid;
    party uuid;
    profile uuid;
    attempt uuid;
    batch uuid;
    personnel_case uuid;
    receipt uuid := uuidv7();
    operation uuid := uuidv7();
    digest bytea := decode(repeat('00',32),'hex');
BEGIN
    INSERT INTO workflows.definitions(company_id,slug,kind) VALUES (cid,'fixture-signing','dag_workflow') RETURNING id INTO def;
    INSERT INTO workflows.versions(company_id,definition_id,version_no,status,engine,graph_json,graph_hash,validation_digest)
    VALUES (cid,def,1,'published','db_dag','{}','fixture','fixture') RETURNING id INTO revision;
    INSERT INTO workflows.instances(company_id,definition_id,version_id,engine,operation_id,input_hash,status,subject_type,subject_id,initiator_id)
    VALUES (cid,def,revision,'db_dag',uuidv7()::text,'fixture','running','personnel_case',sid,actor) RETURNING id INTO instance;
    INSERT INTO workflows.signing_envelopes(company_id,instance_id,route_version,legal_entity_ref,subject_type,subject_id,node_id,revision_kind,
        revision_id,digest,state,operation_id)
    VALUES (cid,instance,1,sid,'contract',sid,uuidv7(),'file',uuidv7(),digest,'pending',uuidv7()) RETURNING id INTO env;
    BEGIN
        UPDATE workflows.signing_envelopes SET legal_entity_ref=uuidv7() WHERE id=env;
        RAISE EXCEPTION 'Юрлицо изменилось до регистрации';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    IF EXISTS (SELECT FROM workflows.signing_register WHERE id = env) THEN RAISE EXCEPTION 'Ненумерованный конверт виден в реестре'; END IF;
    INSERT INTO workflows.signing_parties(company_id,envelope_id,ordinal,identity_ref,authority_ref)
    VALUES (cid,env,1,actor,'simulator-fixture') RETURNING id INTO party;
    INSERT INTO workflows.signing_profiles(company_id,legal_entity_ref,provider,provider_scope_key,profile_version,config_ref,valid_from)
    VALUES (cid,sid,'simulator','profile-fixture',1,uuidv7(),clock_timestamp()) RETURNING id INTO profile;
    INSERT INTO workflows.signing_attempts(company_id,party_id,profile_id,provider_scope_key,process_due_at,provider_expires_at,operation_id)
    VALUES (cid,party,profile,'profile-fixture',clock_timestamp()+interval '10 days',clock_timestamp()+interval '20 minutes',uuidv7()) RETURNING id INTO attempt;
    INSERT INTO files.signing_evidence(company_id,envelope_id,attempt_id,party_id,profile_id,source_node_id,source_revision_kind,
        source_revision_id,source_digest,artifact_node_id,artifact_revision_id,artifact_digest,received_at,verdict,verification_policy,
        receipt_id,operation_id,input_digest)
    VALUES (cid,env,attempt,party,profile,uuidv7(),'file',uuidv7(),digest,uuidv7(),uuidv7(),digest,clock_timestamp(),
        'valid','fixture',receipt,operation,digest);
    BEGIN
        INSERT INTO files.signing_evidence(company_id,envelope_id,attempt_id,party_id,profile_id,source_node_id,source_revision_kind,
            source_revision_id,source_digest,artifact_node_id,artifact_revision_id,artifact_digest,received_at,verdict,verification_policy,
            receipt_id,operation_id,input_digest)
        VALUES (cid,env,attempt,party,profile,uuidv7(),'file',uuidv7(),digest,uuidv7(),uuidv7(),digest,clock_timestamp(),
            'valid','fixture',uuidv7(),operation,digest);
        RAISE EXCEPTION 'Повтор подписного operation_id создал второе доказательство';
    EXCEPTION WHEN unique_violation THEN NULL;
    END;
    BEGIN
        UPDATE workflows.signing_envelopes SET registration_scope_id=uuidv7(),registration_series='TEST',registration_year=2026,
            registration_no=1,issued_at=clock_timestamp() WHERE id=env;
        RAISE EXCEPTION 'Реестр принял произвольное юридическое лицо';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    UPDATE workflows.signing_envelopes SET registration_scope_id=sid,registration_series='TEST',registration_year=2026,
        registration_no=1,issued_at=clock_timestamp() WHERE id=env;
    IF NOT EXISTS (SELECT FROM workflows.signing_register WHERE id=env AND state='pending' AND registration_scope_id=sid) THEN
        RAISE EXCEPTION 'Регистрация ошибочно связана со статусом подписи';
    END IF;
    INSERT INTO workflows.personnel_cases(company_id,employee_id,draft_ref)
    VALUES (cid,actor,uuidv7()) RETURNING id INTO personnel_case;
    INSERT INTO workflows.personnel_batches(company_id,author_id,org_ref,template_revision_id,initiated_by,snapshot_ref,audience_digest,operation_id)
    VALUES (cid,actor,sid,uuidv7(),'company',uuidv7(),digest,uuidv7()) RETURNING id INTO batch;
    UPDATE workflows.personnel_cases SET batch_id=batch,instance_id=instance,state='prepared',version=version+1
    WHERE id=personnel_case AND version=1;
    UPDATE workflows.personnel_batches SET stopped_at=clock_timestamp(),version=version+1 WHERE id=batch AND version=1;
    IF NOT FOUND THEN RAISE EXCEPTION 'Не прошёл CAS остановки кадрового пакета'; END IF;
END
$signing$;

-- F3.6: только узкое расширение DML, совместимый view не получает новый столбец.
SET LOCAL SESSION AUTHORIZATION messenger_runtime;
INSERT INTO notifications.preferences(account_id,user_id,company_id,category)
VALUES ('90000000-0000-7000-8000-000000000001','20000000-0000-7000-8000-000000000001',
    '10000000-0000-7000-8000-000000000001','fixture-channel-modes');
DO $notifications_preferences$
BEGIN
    UPDATE notifications.preferences SET channel_modes='{"email":"daily"}' WHERE category='fixture-channel-modes';
    IF NOT FOUND THEN RAISE EXCEPTION 'Runtime не может обновить channel_modes'; END IF;
    IF has_column_privilege(SESSION_USER,'notifications.preferences','channels_json','UPDATE')
        OR EXISTS (SELECT FROM pg_attribute WHERE attrelid='notifications.ntf_preferences'::regclass AND attname='channel_modes') THEN
        RAISE EXCEPTION 'Грант расширился на прежние колонки или изменился совместимый view';
    END IF;
END
$notifications_preferences$;
RESET SESSION AUTHORIZATION;

-- F4.2: актуальный lease от Tasks разрешает worker сменить состояние один раз.
INSERT INTO calendar.personal_reminders(company_id,id,owner_id,fire_at,tzid,operation_id,wakeup_id)
VALUES ('10000000-0000-7000-8000-000000000001','d0000000-0000-7000-8000-000000000001',
    '20000000-0000-7000-8000-000000000001',clock_timestamp()-interval '5 seconds','UTC',uuidv7(),
    'd0000000-0000-7000-8000-000000000002');
WITH fixture AS (SELECT clock_timestamp()+interval '60 seconds' AS expires_at)
INSERT INTO tasks.wakeups(id,company_id,wakeup_type,dedupe_key,entity_type,entity_id,due_at,available_at,payload_json,status,
    lease_owner,lease_token,lease_expires_at)
SELECT 'd0000000-0000-7000-8000-000000000002','10000000-0000-7000-8000-000000000001','cal.reminder.fire',
    'fixture-fenced-personal','cal.personal_reminder','d0000000-0000-7000-8000-000000000001',clock_timestamp(),expires_at,
    '{"owner_id":"20000000-0000-7000-8000-000000000001","version":1}', 'leased','fixture-worker',77,expires_at FROM fixture;
SET LOCAL SESSION AUTHORIZATION crm_core_worker;
DO $calendar_worker$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    reminder uuid := 'd0000000-0000-7000-8000-000000000001';
    wake uuid := 'd0000000-0000-7000-8000-000000000002';
    person uuid := '20000000-0000-7000-8000-000000000001';
BEGIN
    IF calendar.fire_personal_reminder_v1(cid,reminder,person,2,wake,'fixture-worker',77)
        OR calendar.fire_personal_reminder_v1(cid,reminder,person,1,wake,'fixture-worker',78)
        OR calendar.fire_personal_reminder_v1(cid,reminder,uuidv7(),1,wake,'fixture-worker',77) THEN
        RAISE EXCEPTION 'Сработал неверный owner, version или lease';
    END IF;
    IF NOT calendar.fire_personal_reminder_v1(cid,reminder,person,1,wake,'fixture-worker',77)
        OR calendar.fire_personal_reminder_v1(cid,reminder,person,1,wake,'fixture-worker',77) THEN
        RAISE EXCEPTION 'Сигнал не сработал один раз';
    END IF;
END
$calendar_worker$;
RESET SESSION AUTHORIZATION;

-- F1.11: роль, account, company, kind и lease обязательны в общей очереди CRM.
SET LOCAL flexcrm.company_mode='scoped';
SET LOCAL SESSION AUTHORIZATION crm_core_runtime;
DO $crm_intent_enqueue$
DECLARE
    aid uuid := '90000000-0000-7000-8000-000000000001';
    cid uuid := '10000000-0000-7000-8000-000000000001';
    subject uuid := 'b0000000-0000-7000-8000-000000000001';
    incarnation text := '09000000-0000-7000-8000-000000000002';
    generation text := repeat('a',32);
    digest text := 'jcs-sha256-v1:'||repeat('a',64);
    saved record;
    wrong_scope record;
BEGIN
    SELECT * INTO STRICT saved FROM crm.enqueue_operation_intent_v1(aid,cid,'commerce.stock.post',subject,
        'fixture-crm-intent',digest,'{}',NULL,incarnation,generation);
    PERFORM FROM crm.enqueue_operation_intent_v1(aid,cid,'commerce.stock.post',subject,
        'fixture-crm-recover',digest,'{}',NULL,incarnation,generation);
    IF NOT EXISTS (SELECT FROM crm.enqueue_operation_intent_v1(aid,cid,'commerce.stock.post',subject,
        'fixture-crm-intent',digest,'{}',NULL,incarnation,generation) r WHERE r.operation_id=saved.operation_id) THEN
        RAISE EXCEPTION 'Повтор CRM intent сменил operation ID';
    END IF;
    IF NOT EXISTS (SELECT FROM crm.read_operation_intent_v1(aid,cid,'commerce.stock.post',saved.operation_id,incarnation,generation)
        WHERE state='pending' AND subject_id=subject) THEN
        RAISE EXCEPTION 'Инициатор не видит свою CRM операцию';
    END IF;
    PERFORM set_config('flexcrm.actor_id','20000000-0000-7000-8000-000000000002',true);
    IF EXISTS (SELECT FROM crm.read_operation_intent_v1(aid,cid,'commerce.stock.post',saved.operation_id,incarnation,generation)) THEN
        RAISE EXCEPTION 'Другой actor той же компании видит CRM операцию';
    END IF;
    PERFORM set_config('flexcrm.actor_id','',true);
    IF EXISTS (SELECT FROM crm.read_operation_intent_v1(aid,cid,'commerce.stock.post',saved.operation_id,incarnation,generation)) THEN
        RAISE EXCEPTION 'Отсутствующий actor видит CRM операцию';
    END IF;
    PERFORM set_config('flexcrm.actor_id','20000000-0000-7000-8000-000000000001',true);
    PERFORM set_config('flexcrm.visible_company_ids','{10000000-0000-7000-8000-000000000001,10000000-0000-7000-8000-000000000002}',true);
    FOR wrong_scope IN SELECT * FROM (VALUES
        (aid,'10000000-0000-7000-8000-000000000002'::uuid,incarnation,generation,'scoped'),
        (aid,cid,'09000000-0000-7000-8000-000000000003',generation,'scoped'),
        (aid,cid,incarnation,repeat('b',32),'scoped'),
        ('90000000-0000-7000-8000-000000000002'::uuid,cid,incarnation,generation,'scoped'),
        (aid,cid,incarnation,generation,'holding_all'),
        (aid,cid,incarnation,generation,'company'),
        (aid,cid,incarnation,generation,'')
    ) AS scopes(account_id,company_id,incarnation,generation,mode) LOOP
        PERFORM set_config('flexcrm.account_id',wrong_scope.account_id::text,true);
        PERFORM set_config('flexcrm.company_mode',wrong_scope.mode,true);
        BEGIN
            PERFORM FROM crm.read_operation_intent_v1(wrong_scope.account_id,wrong_scope.company_id,
                'commerce.stock.post',saved.operation_id,wrong_scope.incarnation,wrong_scope.generation);
            RAISE EXCEPTION 'Статус CRM не отклонил неверный scope или версию маркера';
        EXCEPTION WHEN insufficient_privilege THEN NULL;
        END;
    END LOOP;
    PERFORM set_config('flexcrm.company_mode','scoped',true);
    PERFORM set_config('flexcrm.visible_company_ids','{10000000-0000-7000-8000-000000000001}',true);
    BEGIN
        PERFORM FROM crm.claim_operation_intents_v1(aid,cid,'commerce.stock.post','pending',1,30,incarnation,generation);
        RAISE EXCEPTION 'Runtime захватил CRM worker lease';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
END
$crm_intent_enqueue$;
RESET SESSION AUTHORIZATION;
SET LOCAL SESSION AUTHORIZATION crm_core_worker;
DO $crm_intent_claim$
DECLARE
    aid uuid := '90000000-0000-7000-8000-000000000001';
    cid uuid := '10000000-0000-7000-8000-000000000001';
    incarnation text := '09000000-0000-7000-8000-000000000002';
    generation text := repeat('a',32);
    claim record;
BEGIN
    IF EXISTS (SELECT FROM crm.claim_operation_intents_v1(aid,cid,'sales.campaign.deliver','pending',1,30,incarnation,generation)) THEN
        RAISE EXCEPTION 'Sales worker захватил Commerce intent';
    END IF;
    SELECT * INTO STRICT claim FROM crm.claim_operation_intents_v1(aid,cid,'commerce.stock.post','pending',1,30,incarnation,generation);
    IF crm.settle_operation_intent_v1(aid,cid,'commerce.stock.post',claim.operation_id,'submitting',claim.lease_token,
        claim.fencing_token+1,'succeeded',claim.subject_id,claim.input_digest,NULL,NULL,incarnation,generation)
        OR NOT crm.settle_operation_intent_v1(aid,cid,'commerce.stock.post',claim.operation_id,'submitting',claim.lease_token,
        claim.fencing_token,'succeeded',claim.subject_id,claim.input_digest,NULL,NULL,incarnation,generation) THEN
        RAISE EXCEPTION 'Settlement CRM проигнорировал fencing token';
    END IF;
    SELECT * INTO STRICT claim FROM crm.claim_operation_intents_v1(aid,cid,'commerce.stock.post','pending',1,30,incarnation,generation);
    PERFORM set_config('flexcrm.audit_claim_id',claim.operation_id::text,true);
    PERFORM set_config('flexcrm.audit_claim_token',claim.lease_token::text,true);
    PERFORM set_config('flexcrm.audit_claim_fence',claim.fencing_token::text,true);
END
$crm_intent_claim$;
RESET SESSION AUTHORIZATION;
UPDATE crm.operation_intents SET lease_until=clock_timestamp()-interval '1 second'
WHERE operation_id=current_setting('flexcrm.audit_claim_id')::uuid;
SET LOCAL SESSION AUTHORIZATION crm_core_worker;
DO $crm_intent_recover$
DECLARE
    aid uuid := '90000000-0000-7000-8000-000000000001';
    cid uuid := '10000000-0000-7000-8000-000000000001';
    incarnation text := '09000000-0000-7000-8000-000000000002';
    generation text := repeat('a',32);
    old_id uuid := current_setting('flexcrm.audit_claim_id')::uuid;
    old_token uuid := current_setting('flexcrm.audit_claim_token')::uuid;
    old_fence bigint := current_setting('flexcrm.audit_claim_fence')::bigint;
    claim record;
BEGIN
    IF crm.recover_operation_intents_v1(aid,cid,'commerce.stock.post',1,incarnation,generation) <> 1
        OR crm.recover_operation_intents_v1(aid,cid,'commerce.stock.post',1,incarnation,generation) <> 0 THEN
        RAISE EXCEPTION 'Просроченный submitting должен стать uncertain один раз';
    END IF;
    SELECT * INTO STRICT claim FROM crm.claim_operation_intents_v1(aid,cid,'commerce.stock.post','uncertain',1,30,incarnation,generation);
    IF claim.operation_id IS DISTINCT FROM old_id OR claim.lease_token IS NOT DISTINCT FROM old_token
        OR claim.fencing_token <> old_fence+1
        OR crm.settle_operation_intent_v1(aid,cid,'commerce.stock.post',old_id,'uncertain',old_token,
            old_fence,'succeeded',claim.subject_id,claim.input_digest,NULL,NULL,incarnation,generation)
        OR NOT crm.settle_operation_intent_v1(aid,cid,'commerce.stock.post',claim.operation_id,'uncertain',claim.lease_token,
            claim.fencing_token,'succeeded',claim.subject_id,claim.input_digest,NULL,NULL,incarnation,generation) THEN
        RAISE EXCEPTION 'Recovery CRM сменил operation ID или оставил старый lease действующим';
    END IF;
END
$crm_intent_recover$;
RESET SESSION AUTHORIZATION;

-- F5.1: до SocKit в одной очереди Feed лежат намерения компании и холдинга.
SET LOCAL SESSION AUTHORIZATION feed_runtime;
SET LOCAL flexcrm.company_mode='holding_all';
SELECT state FROM feed.enqueue_publication_intent_v1(NULL,'fixture-feed-holding',uuidv7(),
    decode(repeat('00',32),'hex'),decode(repeat('10',48),'hex'),'fixture-key-1','e0000000-0000-7000-8000-000000000001');
SET LOCAL flexcrm.company_mode='scoped';
SELECT state FROM feed.enqueue_publication_intent_v1('10000000-0000-7000-8000-000000000001','fixture-feed-company',
    'e0000000-0000-7000-8000-000000000003',decode(repeat('11',32),'hex'),decode(repeat('11',48),'hex'),
    'fixture-key-1','e0000000-0000-7000-8000-000000000002');
DO $feed_publication_runtime$
BEGIN
    IF EXISTS (SELECT FROM feed.read_publication_intent_v1('e0000000-0000-7000-8000-000000000001'))
        OR NOT EXISTS (SELECT FROM feed.read_publication_intent_v1('e0000000-0000-7000-8000-000000000002') WHERE state='pending') THEN
        RAISE EXCEPTION 'Публикации не разделены согласно области компании и холдинга';
    END IF;
    IF NOT EXISTS (SELECT FROM feed.enqueue_publication_intent_v1('10000000-0000-7000-8000-000000000001','fixture-feed-company',
        uuidv7(),decode(repeat('11',32),'hex'),decode(repeat('22',48),'hex'),'fixture-key-2',uuidv7())
        WHERE operation_id='e0000000-0000-7000-8000-000000000002'
          AND post_id='e0000000-0000-7000-8000-000000000003') THEN
        RAISE EXCEPTION 'Повтор публикации сменил canonical post ID или operation ID';
    END IF;
    PERFORM set_config('flexcrm.actor_id','20000000-0000-7000-8000-000000000002',true);
    IF EXISTS (SELECT FROM feed.read_publication_intent_v1('e0000000-0000-7000-8000-000000000002')) THEN
        RAISE EXCEPTION 'Другой actor той же компании видит Feed operation';
    END IF;
    PERFORM set_config('flexcrm.actor_id','20000000-0000-7000-8000-000000000001',true);
    BEGIN
        PERFORM FROM feed.enqueue_publication_intent_v1('10000000-0000-7000-8000-000000000001','fixture-feed-company',
            uuidv7(),decode(repeat('22',32),'hex'),decode(repeat('22',48),'hex'),'fixture-key-2',uuidv7());
        RAISE EXCEPTION 'Повтор публикации с изменённым вводом принят';
    EXCEPTION WHEN invalid_parameter_value THEN NULL;
    END;
    BEGIN
        PERFORM FROM feed.enqueue_publication_intent_v1('10000000-0000-7000-8000-000000000001','fixture-feed-no-payload',
            uuidv7(),decode(repeat('22',32),'hex'),NULL,NULL,uuidv7());
        RAISE EXCEPTION 'Публикация принята без защищённого payload';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    BEGIN
        PERFORM payload_ciphertext FROM feed.publication_intents;
        RAISE EXCEPTION 'Runtime прочитал шифротекст напрямую';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    BEGIN
        PERFORM FROM feed.claim_publication_intent_v1(30);
        RAISE EXCEPTION 'Runtime получил worker lease публикации';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
END
$feed_publication_runtime$;
SET LOCAL flexcrm.company_id='10000000-0000-7000-8000-000000000002';
SET LOCAL flexcrm.visible_company_ids='{10000000-0000-7000-8000-000000000002}';
SELECT state FROM feed.enqueue_publication_intent_v1('10000000-0000-7000-8000-000000000002','fixture-feed-company-b',
    uuidv7(),decode(repeat('33',32),'hex'),decode(repeat('33',48),'hex'),'fixture-key-1',uuidv7());
RESET SESSION AUTHORIZATION;
SET LOCAL flexcrm.visible_company_ids='{10000000-0000-7000-8000-000000000001,10000000-0000-7000-8000-000000000002}';
SET LOCAL feed.publication_incarnation='09000000-0000-7000-8000-000000000002';
SET LOCAL feed.publication_recovery_generation='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
SET LOCAL SESSION AUTHORIZATION feed_worker;
DO $feed_publication_worker$
DECLARE
    a uuid := '10000000-0000-7000-8000-000000000001';
    b uuid := '10000000-0000-7000-8000-000000000002';
    claimed record;
    company_a record;
BEGIN
    SELECT * INTO STRICT claimed FROM feed.claim_publication_intent_v1(30);
    IF claimed.company_id IS DISTINCT FROM b OR claimed.scope_kind <> 'company'
        OR claimed.payload_ciphertext IS DISTINCT FROM decode(repeat('33',48),'hex')
        OR EXISTS (SELECT FROM feed.claim_publication_intent_v1(30)) THEN
        RAISE EXCEPTION 'Worker Б получил публикацию из A или холдинга';
    END IF;
    PERFORM set_config('flexcrm.company_id',a::text,true);
    IF feed.complete_publication_intent_v1(claimed.id,claimed.lease_token,claimed.fencing_token,'published',uuidv7(),NULL) THEN
        RAISE EXCEPTION 'Worker A завершил публикацию Б';
    END IF;
    SELECT * INTO STRICT company_a FROM feed.claim_publication_intent_v1(30);
    IF company_a.company_id IS DISTINCT FROM a OR company_a.payload_ciphertext IS DISTINCT FROM decode(repeat('11',48),'hex')
        OR company_a.payload_key_version IS DISTINCT FROM 'fixture-key-1' OR EXISTS (SELECT FROM feed.claim_publication_intent_v1(30)) THEN
        RAISE EXCEPTION 'Worker A получил чужую публикацию или перезаписанный снимок';
    END IF;
    PERFORM set_config('flexcrm.company_mode','holding_all',true);
    IF feed.complete_publication_intent_v1(company_a.id,company_a.lease_token,company_a.fencing_token,'published',uuidv7(),NULL) THEN
        RAISE EXCEPTION 'Holding worker завершил публикацию A';
    END IF;
    SELECT * INTO STRICT claimed FROM feed.claim_publication_intent_v1(30);
    IF claimed.scope_kind <> 'holding' OR claimed.company_id IS NOT NULL
        OR EXISTS (SELECT FROM feed.claim_publication_intent_v1(30))
        OR feed.complete_publication_intent_v1(claimed.id,claimed.lease_token,claimed.fencing_token+1,'published',uuidv7(),NULL)
        OR NOT feed.complete_publication_intent_v1(claimed.id,claimed.lease_token,claimed.fencing_token,'uncertain',NULL,'fixture_wait') THEN
        RAISE EXCEPTION 'Неверный scope или CAS lease публикации холдинга';
    END IF;
    PERFORM set_config('flexcrm.company_mode','scoped',true);
    PERFORM set_config('feed.publication_recovery_generation',repeat('b',32),true);
    BEGIN
        PERFORM FROM feed.claim_publication_intent_v1(30);
        RAISE EXCEPTION 'Claim разрешил неверное поколение Feed';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
    PERFORM set_config('flexcrm.audit_feed_lease_id',company_a.id::text,true);
    PERFORM set_config('flexcrm.audit_feed_lease_token',company_a.lease_token::text,true);
    PERFORM set_config('flexcrm.audit_feed_lease_fence',company_a.fencing_token::text,true);
END
$feed_publication_worker$;
RESET SESSION AUTHORIZATION;
UPDATE public.tenant_binding SET recovery_generation=repeat('b',32) WHERE singleton;
SET LOCAL SESSION AUTHORIZATION feed_worker;
DO $feed_recovery$
DECLARE
    old_id uuid := current_setting('flexcrm.audit_feed_lease_id')::uuid;
    old_token uuid := current_setting('flexcrm.audit_feed_lease_token')::uuid;
    old_fence bigint := current_setting('flexcrm.audit_feed_lease_fence')::bigint;
    recovered record;
BEGIN
    IF feed.complete_publication_intent_v1(old_id,old_token,old_fence,'published',uuidv7(),NULL) THEN
        RAISE EXCEPTION 'Lease предыдущего recovery generation разрешил завершение';
    END IF;
    SELECT * INTO STRICT recovered FROM feed.claim_publication_intent_v1(30);
    IF recovered.id IS DISTINCT FROM old_id OR recovered.state<>'uncertain'
        OR recovered.fencing_token<>old_fence+1 OR recovered.lease_token IS NOT DISTINCT FROM old_token THEN
        RAISE EXCEPTION 'Recovery Feed не вернул исходное намерение и новый lease';
    END IF;
END
$feed_recovery$;
RESET SESSION AUTHORIZATION;
DO $feed_neighbor_lease$
BEGIN
    IF NOT EXISTS (SELECT FROM feed.publication_intents WHERE company_id='10000000-0000-7000-8000-000000000002'
        AND state='submitting' AND lease_generation=repeat('a',32)) THEN
        RAISE EXCEPTION 'Recovery компании A изменил lease соседней компании';
    END IF;
END
$feed_neighbor_lease$;
\echo Проверены membership и company fence, личный сигнал под Worker, права каналов, scoped CRM и Feed очереди, перевод, атрибуция, реестр и кадровый черновик.
