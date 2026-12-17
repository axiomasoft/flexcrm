\set ON_ERROR_STOP on
BEGIN READ ONLY;
SET LOCAL search_path=pg_catalog,pg_temp;
SET LOCAL flexcrm.account_id='90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id='10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.visible_company_ids='{10000000-0000-7000-8000-000000000001}';
SET LOCAL flexcrm.company_mode='scoped';
SET LOCAL flexcrm.actor_id='20000000-0000-7000-8000-000000000001';
DO $replay$
DECLARE
    aid uuid := '90000000-0000-7000-8000-000000000001';
    cid uuid := '10000000-0000-7000-8000-000000000001';
    inc text := '09000000-0000-7000-8000-000000000002';
    gen text := repeat('a',32);
    digest text := 'jcs-sha256-v1:'||repeat('a',64);
    saved record;
BEGIN
    SELECT * INTO STRICT saved FROM crm.replay_operation_intent_v1(aid,cid,'commerce.checkout.place','lost-202-checkout',digest,inc,gen);
    IF saved.subject_id IS DISTINCT FROM '5b000000-0000-7000-8000-000000000005'::uuid OR saved.state<>'pending'
        OR NOT EXISTS (SELECT FROM crm.read_operation_intent_v1(aid,cid,'commerce.checkout.place',saved.operation_id,inc,gen)
            WHERE subject_id=saved.subject_id AND state=saved.state) THEN
        RAISE EXCEPTION 'Потерянный 202 не восстановил исходные ID и состояние';
    END IF;
    BEGIN
        PERFORM FROM crm.replay_operation_intent_v1(aid,cid,'commerce.checkout.place','lost-202-checkout',
            'jcs-sha256-v1:'||repeat('b',64),inc,gen);
        RAISE EXCEPTION 'Изменённый digest принят';
    EXCEPTION WHEN raise_exception THEN
        IF SQLERRM <> 'idempotency_payload_mismatch' THEN RAISE; END IF;
    END;
    IF EXISTS (SELECT FROM crm.replay_operation_intent_v1(aid,cid,'commerce.checkout.place','unknown',digest,inc,gen)) THEN
        RAISE EXCEPTION 'Отсутствующий ключ породил операцию';
    END IF;
    PERFORM set_config('flexcrm.actor_id',uuidv7()::text,true);
    IF EXISTS (SELECT FROM crm.replay_operation_intent_v1(aid,cid,'commerce.checkout.place','lost-202-checkout',digest,inc,gen)) THEN
        RAISE EXCEPTION 'Другой actor восстановил чужой checkout';
    END IF;
END
$replay$;
COMMIT;
\echo В новом LOGIN восстановлены исходный checkout и статус после потери 202.
