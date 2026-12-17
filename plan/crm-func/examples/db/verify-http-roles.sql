\set ON_ERROR_STOP on
BEGIN;
SET LOCAL search_path=pg_catalog,pg_temp;
SET LOCAL flexcrm.account_id='90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id='10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.visible_company_ids='{10000000-0000-7000-8000-000000000001}';
SET LOCAL flexcrm.company_mode='scoped';
SET LOCAL flexcrm.actor_id='20000000-0000-7000-8000-000000000001';
DO $role$
DECLARE
    cid uuid := '10000000-0000-7000-8000-000000000001';
    other uuid := '10000000-0000-7000-8000-000000000002';
    actor uuid := '20000000-0000-7000-8000-000000000001';
    def uuid := '5b000000-0000-7000-8000-000000000001';
    rev uuid := '5b000000-0000-7000-8000-000000000002';
    inst uuid := '5b000000-0000-7000-8000-000000000003';
    env uuid := '5b000000-0000-7000-8000-000000000004';
    sid uuid := '5b000000-0000-7000-8000-000000000005';
    party uuid := '5b000000-0000-7000-8000-000000000006';
    profile uuid := '5b000000-0000-7000-8000-000000000007';
    attempt uuid := '5b000000-0000-7000-8000-000000000008';
    run uuid := '5b000000-0000-7000-8000-000000000009';
    submission uuid := '5b000000-0000-7000-8000-000000000010';
    batch uuid := '5b000000-0000-7000-8000-000000000011';
    segment uuid;
    campaign uuid;
    page uuid;
    rel uuid;
    release_page uuid;
    form uuid;
    draft uuid;
    op uuid;
    d bytea := decode(repeat('00',32),'hex');
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$' OR current_setting('server_version_num')::integer/10000<>19 THEN
        RAISE EXCEPTION 'Проверка ролей ожидает PostgreSQL 19 *_test';
    END IF;
    IF SESSION_USER='crm_core_runtime' THEN
        INSERT INTO workflows.definitions(company_id,id,slug,kind) VALUES (cid,def,'role-signing','dag_workflow');
        INSERT INTO workflows.versions(company_id,id,definition_id,version_no,status,engine,graph_json,graph_hash,validation_digest)
        VALUES (cid,rev,def,1,'published','db_dag','{}','fixture','fixture');
        INSERT INTO workflows.instances(company_id,id,definition_id,version_id,engine,operation_id,input_hash,status,subject_type,subject_id,initiator_id)
        VALUES (cid,inst,def,rev,'db_dag',uuidv7()::text,'fixture','running','personnel_case',sid,actor);
        INSERT INTO workflows.signing_envelopes(company_id,id,instance_id,route_version,legal_entity_ref,subject_type,subject_id,
            node_id,revision_kind,revision_id,digest,operation_id)
        VALUES (cid,env,inst,1,sid,'contract',sid,uuidv7(),'file',uuidv7(),d,uuidv7());
        INSERT INTO workflows.signing_parties(company_id,id,envelope_id,ordinal,identity_ref,authority_ref)
        VALUES (cid,party,env,1,actor,'fixture');
        INSERT INTO workflows.signing_profiles(company_id,id,legal_entity_ref,provider,provider_scope_key,profile_version,config_ref,valid_from)
        VALUES (cid,profile,sid,'simulator','role-fixture',1,uuidv7(),clock_timestamp());
        SELECT operation_id INTO STRICT op FROM crm.enqueue_operation_intent_v1(
            '90000000-0000-7000-8000-000000000001',cid,'workflows.signing.dispatch',attempt,
            'role-fixture-signing','jcs-sha256-v1:'||repeat('c',64),'{}',NULL,
            '09000000-0000-7000-8000-000000000002',repeat('a',32));
        INSERT INTO workflows.signing_attempts(company_id,id,party_id,profile_id,provider_scope_key,process_due_at,provider_expires_at,operation_id)
        VALUES (cid,attempt,party,profile,'role-fixture',clock_timestamp()+interval '1 day',clock_timestamp()+interval '1 hour',op);
        BEGIN
            UPDATE workflows.signing_attempts SET state='confirmed',evidence_id=uuidv7() WHERE id=attempt;
            RAISE EXCEPTION 'Runtime подтверждает подпись напрямую';
        EXCEPTION WHEN insufficient_privilege THEN NULL;
        END;
        BEGIN
            PERFORM config_ref FROM workflows.signing_profiles WHERE id=profile;
            RAISE EXCEPTION 'Runtime раскрывает закрытый профиль';
        EXCEPTION WHEN insufficient_privilege THEN NULL;
        END;

        UPDATE workflows.signing_envelopes SET registration_scope_id=sid,registration_series='TEST',registration_year=2026,
            registration_no=1,issued_at=clock_timestamp(),version=version+1 WHERE id=env AND version=1;
        IF NOT FOUND OR NOT EXISTS (SELECT FROM workflows.signing_register WHERE id=env AND state='draft') THEN
            RAISE EXCEPTION 'Runtime не может зарегистрировать draft или прочитать представление';
        END IF;
        INSERT INTO workflows.personnel_cases(company_id,employee_id,draft_ref)
        VALUES (cid,actor,uuidv7()) RETURNING id INTO draft;
        UPDATE workflows.personnel_cases SET draft_ref=uuidv7(),version=version+1 WHERE id=draft AND version=1;
        IF NOT FOUND THEN RAISE EXCEPTION 'Runtime не изменил свой черновик'; END IF;
        PERFORM set_config('flexcrm.actor_id',uuidv7()::text,true);
        IF EXISTS (SELECT FROM workflows.personnel_cases WHERE id=draft) THEN RAISE EXCEPTION 'Раскрыт чужой черновик'; END IF;
        PERFORM set_config('flexcrm.actor_id',actor::text,true);
        INSERT INTO workflows.personnel_batches (company_id,id,author_id,org_ref,template_revision_id,initiated_by,snapshot_ref,audience_digest,operation_id)
        VALUES (cid,batch,actor,sid,rev,'company',uuidv7(),d,uuidv7());
        UPDATE workflows.personnel_batches SET stopped_at=clock_timestamp(),version=version+1 WHERE id=batch AND version=1;
        IF NOT FOUND THEN RAISE EXCEPTION 'Runtime не остановил кадровый пакет'; END IF;

        INSERT INTO sales.segments(company_id,name,owner_id,mode,rule_version)
        VALUES (cid,'Role fixture',actor,'static',1) RETURNING id INTO segment;
        INSERT INTO sales.campaigns(company_id,name,segment_id,segment_version,owner_id,list_id,channel,purpose)
        VALUES (cid,'Role fixture',segment,1,actor,uuidv7(),'email','marketing') RETURNING id INTO campaign;
        INSERT INTO sales.campaign_runs(company_id,id,campaign_id,segment_id,segment_version,snapshot,snapshot_digest,
            destination_key_version,scheduled_at,operation_id)
        VALUES (cid,run,campaign,segment,1,'{}',d,1,clock_timestamp(),uuidv7());
        UPDATE sales.campaign_runs SET state='paused',version=version+1 WHERE id=run AND version=1;
        IF NOT FOUND THEN RAISE EXCEPTION 'Runtime не поставил run на паузу'; END IF;

        INSERT INTO sites.sites(company_id,id,hostname,owner_id) VALUES (cid,sid,'role-fixture.example.test',actor);
        INSERT INTO sites.pages(company_id,site_id,editor_id) VALUES (cid,sid,actor) RETURNING id INTO page;
        INSERT INTO sites.page_versions(company_id,site_id,page_id,revision_no,title,blocks,digest,schema_version)
        VALUES (cid,sid,page,1,'Role fixture','[]',d,1);
        INSERT INTO sites.releases(company_id,site_id,release_no,manifest_digest,author_id,operation_id)
        VALUES (cid,sid,1,d,actor,uuidv7()) RETURNING id INTO rel;
        INSERT INTO sites.release_pages(company_id,site_id,release_id,path,page_id,revision_no)
        VALUES (cid,sid,rel,'/',page,1) RETURNING id INTO release_page;
        INSERT INTO sites.form_versions(company_id,site_id,page_id,revision_no,block_key,mapping)
        VALUES (cid,sid,page,1,'form','{}') RETURNING id INTO form;
        op := uuidv7();
        PERFORM set_config('sites.active_site_id',sid::text,true);
        PERFORM set_config('sites.submission_operation_id',op::text,true);
        INSERT INTO sites.submissions(company_id,id,site_id,release_id,release_page_id,page_id,revision_no,form_version_id,operation_id,payload_ref,payload_digest)
        VALUES (cid,submission,sid,rel,release_page,page,1,form,op,uuidv7(),d);
        IF NOT EXISTS (SELECT FROM sites.submissions WHERE id=submission AND state='accepted') THEN
            RAISE EXCEPTION 'Приём формы не возвращает статус';
        END IF;
        PERFORM set_config('sites.submission_operation_id',uuidv7()::text,true);
        IF EXISTS (SELECT FROM sites.submissions WHERE id=submission) THEN RAISE EXCEPTION 'Раскрыта чужая квитанция формы'; END IF;

        PERFORM FROM crm.enqueue_operation_intent_v1(
            '90000000-0000-7000-8000-000000000001',cid,'commerce.checkout.place',sid,
            'lost-202-checkout','jcs-sha256-v1:'||repeat('a',64),'{"ciphertext":"fixture-original","nonce":"nonce-1"}',NULL,
            '09000000-0000-7000-8000-000000000002',repeat('a',32));

        PERFORM set_config('flexcrm.company_id',other::text,true);
        PERFORM set_config('flexcrm.visible_company_ids',ARRAY[other]::text,true);
        IF EXISTS (SELECT FROM workflows.signing_register WHERE id=env)
            OR EXISTS (SELECT FROM workflows.personnel_batches WHERE id=batch)
            OR EXISTS (SELECT FROM sales.campaign_runs WHERE id=run) THEN
            RAISE EXCEPTION 'Runtime читает строки чужой компании';
        END IF;
    ELSIF SESSION_USER='crm_core_worker' THEN
        SELECT operation_id INTO STRICT op FROM crm.claim_operation_intents_v1(
            '90000000-0000-7000-8000-000000000001',cid,'workflows.signing.dispatch','pending',1,30,
            '09000000-0000-7000-8000-000000000002',repeat('a',32))
        WHERE subject_id=attempt;
        UPDATE workflows.signing_attempts SET state='sent',sent_at=clock_timestamp() WHERE id=attempt AND operation_id=op AND state='intent';
        IF NOT FOUND THEN RAISE EXCEPTION 'Worker не завершил отправку'; END IF;
        UPDATE sites.submissions SET state='linked',request_id=uuidv7() WHERE id=submission AND state='accepted';
        IF NOT FOUND THEN RAISE EXCEPTION 'Worker не связал принятую форму'; END IF;
        UPDATE sales.campaign_runs SET state='running' WHERE id=run AND state='paused';
        IF NOT FOUND THEN RAISE EXCEPTION 'Worker не обработал запуск'; END IF;
        PERFORM set_config('flexcrm.company_id',other::text,true);
        PERFORM set_config('flexcrm.visible_company_ids',ARRAY[other]::text,true);
        IF EXISTS (SELECT FROM workflows.signing_register WHERE id=env)
            OR EXISTS (SELECT FROM sites.submissions WHERE id=submission) THEN
            RAISE EXCEPTION 'Worker читает строки чужой компании';
        END IF;
    ELSIF SESSION_USER='office_files_worker' THEN
        INSERT INTO files.signing_evidence(company_id,id,envelope_id,attempt_id,party_id,profile_id,source_node_id,source_revision_kind,
            source_revision_id,source_digest,artifact_node_id,artifact_revision_id,artifact_digest,received_at,
            verdict,verification_policy,receipt_id,operation_id,input_digest)
        VALUES (cid,'5b000000-0000-7000-8000-000000000012',env,attempt,party,profile,uuidv7(),'file',
            uuidv7(),d,uuidv7(),uuidv7(),d,clock_timestamp(),'valid','role-fixture',uuidv7(),uuidv7(),d);
    ELSIF SESSION_USER='office_files_runtime' THEN
        PERFORM set_config('vaulter.tenant_id',cid::text,true);
        IF NOT EXISTS (SELECT FROM files.signing_evidence WHERE id='5b000000-0000-7000-8000-000000000012') THEN
            RAISE EXCEPTION 'Files runtime не читает допущенное доказательство';
        END IF;
        BEGIN
            INSERT INTO files.signing_evidence(company_id,id) VALUES (cid,uuidv7());
            RAISE EXCEPTION 'Files runtime получил право записи доказательства';
        EXCEPTION WHEN insufficient_privilege THEN NULL;
        END;
        PERFORM set_config('vaulter.tenant_id',other::text,true);
        IF EXISTS (SELECT FROM files.signing_evidence WHERE id='5b000000-0000-7000-8000-000000000012') THEN
            RAISE EXCEPTION 'Files runtime читает доказательство чужого Vaulter tenant';
        END IF;
    ELSE
        RAISE EXCEPTION 'Проверка требует штатный login CRM или Files';
    END IF;
END
$role$;
COMMIT;
\echo Проверены команды и раздельный доступ под фактическим login.
