\set ON_ERROR_STOP on
BEGIN;
SET LOCAL flexcrm.account_id='90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.actor_id='20000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_role_id='30000000-0000-7000-8000-000000000001';
SET LOCAL feed.publication_incarnation='09000000-0000-7000-8000-000000000002';
SET LOCAL feed.publication_recovery_generation='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
DO $holding$
DECLARE
    a constant uuid := '10000000-0000-7000-8000-000000000001';
    b constant uuid := '10000000-0000-7000-8000-000000000002';
    post constant uuid := '63000000-0000-7000-8000-000000000001';
    op constant uuid := '63000000-0000-7000-8000-000000000002';
    command_key constant text := 'fixture-holding-origin-replay';
    digest constant bytea := decode(repeat('67',32),'hex');
    payload constant bytea := decode(repeat('34',48),'hex');
    fixture record;
    lease record;
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer/10000<>19
        OR SESSION_USER NOT IN ('feed_runtime','feed_worker') THEN
        RAISE EXCEPTION 'Проверка требует штатный Feed login и PostgreSQL 19 *_test';
    END IF;
    PERFORM set_config('flexcrm.company_id',a::text,true);
    PERFORM set_config('flexcrm.visible_company_ids',ARRAY[a,b]::text,true);
    PERFORM set_config('flexcrm.company_mode','holding_all',true);
    IF SESSION_USER='feed_runtime' THEN
        PERFORM FROM feed.enqueue_publication_intent_v1(NULL,command_key,post,digest,payload,'fixture-key',op);
        IF NOT EXISTS (SELECT FROM feed.read_publication_intent_v1(op) WHERE post_id=post AND state='pending') THEN
            RAISE EXCEPTION 'Инициатор не видит намерение холдинга';
        END IF;
    END IF;

    FOR fixture IN SELECT * FROM (VALUES
        ('',ARRAY[a,b],'holding_all'),
        (a::text,ARRAY[b],'holding_all'),
        (a::text,ARRAY[a,b],'holding_subtree'),
        (a::text,ARRAY[a,b],'')
    ) AS contexts(company_id,visible,mode)
    LOOP
        PERFORM set_config('flexcrm.company_id',fixture.company_id,true);
        PERFORM set_config('flexcrm.visible_company_ids',fixture.visible::text,true);
        PERFORM set_config('flexcrm.company_mode',fixture.mode,true);
        IF SESSION_USER='feed_runtime' THEN
            IF EXISTS (SELECT FROM feed.read_publication_intent_v1(op)) THEN
                RAISE EXCEPTION 'Недопущенный контекст прочитал намерение холдинга';
            END IF;
            BEGIN
                PERFORM FROM feed.enqueue_publication_intent_v1(NULL,'fixture-holding-invalid',uuidv7(),
                    digest,payload,'fixture-key',uuidv7());
                RAISE EXCEPTION 'Недопущенный контекст создал намерение холдинга';
            EXCEPTION WHEN insufficient_privilege THEN
                IF SQLERRM <> 'publication_context_denied' THEN RAISE; END IF;
            END;
        ELSE
            BEGIN
                PERFORM FROM feed.claim_publication_intent_v1(30);
                RAISE EXCEPTION 'Недопущенный worker прошёл claim';
            EXCEPTION WHEN insufficient_privilege THEN
                IF SQLERRM <> 'tenant_scope_mismatch' THEN RAISE; END IF;
            END;
            BEGIN
                PERFORM feed.complete_publication_intent_v1(uuidv7(),uuidv7(),0,'uncertain',NULL,'fixture_wait');
                RAISE EXCEPTION 'Недопущенный worker прошёл settlement';
            EXCEPTION WHEN insufficient_privilege THEN
                IF SQLERRM <> 'tenant_scope_mismatch' THEN RAISE; END IF;
            END;
        END IF;
    END LOOP;

    -- Компания Б тоже видима для того же actor, но не является origin.
    PERFORM set_config('flexcrm.company_id',b::text,true);
    PERFORM set_config('flexcrm.visible_company_ids',ARRAY[a,b]::text,true);
    PERFORM set_config('flexcrm.company_mode','holding_all',true);
    IF SESSION_USER='feed_runtime' THEN
        IF EXISTS (SELECT FROM feed.read_publication_intent_v1(op)) THEN
            RAISE EXCEPTION 'Соседняя активная компания получила статус холдинга';
        END IF;
        BEGIN
            PERFORM FROM feed.enqueue_publication_intent_v1(NULL,command_key,uuidv7(),digest,payload,'fixture-key',uuidv7());
            RAISE EXCEPTION 'Коллизия K раскрыла чужое намерение или создала второе';
        EXCEPTION WHEN insufficient_privilege THEN
            IF SQLERRM <> 'publication_context_denied' THEN RAISE; END IF;
        END;
    ELSE
        IF EXISTS (SELECT FROM feed.claim_publication_intent_v1(30)) THEN
            RAISE EXCEPTION 'Worker компании Б захватил намерение холдинга компании A';
        END IF;
        PERFORM set_config('flexcrm.company_id',a::text,true);
        PERFORM set_config('flexcrm.company_mode','scoped',true);
        IF EXISTS (SELECT FROM feed.claim_publication_intent_v1(30)) THEN
            RAISE EXCEPTION 'Обычный company worker захватил строку холдинга';
        END IF;
        PERFORM set_config('flexcrm.company_mode','holding_all',true);
        SELECT * INTO STRICT lease FROM feed.claim_publication_intent_v1(30);
        IF lease.origin_company_id IS DISTINCT FROM a OR lease.company_id IS NOT NULL OR lease.operation_id IS DISTINCT FROM op THEN
            RAISE EXCEPTION 'Холдинг потерял origin после постановки';
        END IF;
        PERFORM set_config('flexcrm.company_id',b::text,true);
        IF feed.complete_publication_intent_v1(lease.id,lease.lease_token,lease.fencing_token,'cancelled',NULL,NULL) THEN
            RAISE EXCEPTION 'Worker компании Б завершил намерение компании A';
        END IF;
        PERFORM set_config('flexcrm.company_id',a::text,true);
        IF NOT feed.complete_publication_intent_v1(lease.id,lease.lease_token,lease.fencing_token,'cancelled',NULL,NULL) THEN
            RAISE EXCEPTION 'Активная компания-инициатор не завершила намерение';
        END IF;
    END IF;
END
$holding$;
COMMIT;
\echo Проверены обязательный scope и исходная компания holding intent под штатным Feed login.
