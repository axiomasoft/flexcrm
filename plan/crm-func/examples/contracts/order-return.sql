-- F7.3. Run this standalone psql example as the isolated fixture DBA after
-- applying crm-intents.sql. It creates the proposed function and rolls back
-- both the function and the fixtures. Copy only the DDL block to a migration.
\set ON_ERROR_STOP on
BEGIN;
SET LOCAL ROLE crm_core_owner;

CREATE FUNCTION crm.read_commerce_order_return_v1(
    p_account_id uuid, p_company_id uuid, p_order_id uuid, p_return_request_ref uuid,
    p_stage text, p_return_id uuid, p_digest text, p_operation_id uuid,
    p_incarnation text, p_generation text
) RETURNS TABLE (
    operation_id uuid, state text, return_id uuid, next_check_at timestamptz, error_code text
)
LANGUAGE plpgsql SECURITY DEFINER STABLE
SET search_path = pg_catalog, crm, pg_temp
AS $return$
DECLARE
    request_key text;
    stage_key text;
    saved crm.operation_intents%ROWTYPE;
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(
        p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_runtime'
    );
    IF NULLIF(current_setting('flexcrm.actor_id', true), '') IS NULL THEN
        RAISE EXCEPTION 'commerce_return_actor_required' USING ERRCODE = '42501';
    END IF;
    IF p_order_id IS NULL OR p_return_request_ref IS NULL OR p_stage IS NULL
        OR p_stage NOT IN ('request', 'receive')
        OR (p_stage = 'receive') IS DISTINCT FROM (p_return_id IS NOT NULL)
        OR (p_digest IS NULL AND p_operation_id IS NULL)
        OR (p_digest IS NOT NULL AND p_digest COLLATE "C" !~ '^jcs-sha256-v1:[0-9a-f]{64}$') THEN
        RAISE EXCEPTION 'invalid_commerce_return_lookup' USING ERRCODE = '22023';
    END IF;

    -- The trusted Commerce coordinator has already authorized this order and
    -- action. Restrict its projection to the exact kind, subject, ref and stage.
    request_key := 'return:v1:' || encode(sha256(convert_to(format(
        'request:%s:%s:%s:%s', p_account_id, p_company_id, p_order_id, p_return_request_ref
    ), 'UTF8')), 'hex');
    IF p_stage = 'receive' THEN
        IF NOT EXISTS (
            SELECT 1 FROM crm.operation_intents AS i
            WHERE i.account_id = p_account_id AND i.company_id = p_company_id
              AND i.kind = 'commerce.order.inventory' AND i.subject_id = p_order_id
              AND i.idem_key = request_key AND i.payload->>'returnStage' = 'request'
              AND i.payload->>'returnRequestRef' = p_return_request_ref::text
              AND i.state = 'succeeded' AND i.result_ref = p_return_id
        ) THEN
            RETURN;
        END IF;
        stage_key := 'return:v1:' || encode(sha256(convert_to(format(
            'receive:%s:%s:%s:%s', p_account_id, p_company_id, p_order_id, p_return_id
        ), 'UTF8')), 'hex');
    ELSE
        stage_key := request_key;
    END IF;

    SELECT i.* INTO saved FROM crm.operation_intents AS i
    WHERE i.account_id = p_account_id AND i.company_id = p_company_id
      AND i.kind = 'commerce.order.inventory' AND i.subject_id = p_order_id
      AND i.idem_key = stage_key AND i.payload->>'returnStage' = p_stage
      AND i.payload->>'returnRequestRef' = p_return_request_ref::text
      AND (p_return_id IS NULL OR i.payload->>'returnId' = p_return_id::text)
      AND (p_operation_id IS NULL OR i.operation_id = p_operation_id);
    IF NOT FOUND THEN
        RETURN;
    END IF;
    IF p_digest IS NOT NULL AND saved.input_digest IS DISTINCT FROM p_digest THEN
        RAISE EXCEPTION 'commerce_return_digest_mismatch' USING ERRCODE = 'P0001';
    END IF;

    RETURN QUERY SELECT saved.operation_id, saved.state,
        CASE WHEN saved.state = 'succeeded' THEN saved.result_ref END,
        CASE WHEN saved.state IN ('pending', 'uncertain') THEN GREATEST(saved.available_at, saved.lease_until) END,
        saved.error_code;
END
$return$;

REVOKE ALL ON FUNCTION crm.read_commerce_order_return_v1(
    uuid, uuid, uuid, uuid, text, uuid, text, uuid, text, text
) FROM PUBLIC, crm_core_worker;
GRANT EXECUTE ON FUNCTION crm.read_commerce_order_return_v1(
    uuid, uuid, uuid, uuid, text, uuid, text, uuid, text, text
) TO crm_core_runtime;
RESET ROLE;

-- Probe against the tenant binding used by verify-checkout-replay.sql.
SET LOCAL search_path = pg_catalog, pg_temp;
SET LOCAL flexcrm.account_id = '90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.visible_company_ids = '{10000000-0000-7000-8000-000000000001}';
SET LOCAL flexcrm.company_mode = 'scoped';
SET LOCAL flexcrm.actor_id = '20000000-0000-7000-8000-000000000001';

SET LOCAL ROLE crm_core_owner;
WITH fixture AS (
    SELECT '90000000-0000-7000-8000-000000000001'::uuid AS account_id,
        '10000000-0000-7000-8000-000000000001'::uuid AS company_id,
        '20000000-0000-7000-8000-000000000001'::uuid AS actor_id,
        '5b000000-0000-7000-8000-000000000006'::uuid AS order_id,
        '5b000000-0000-7000-8000-000000000008'::uuid AS request_ref,
        '5b000000-0000-7000-8000-000000000009'::uuid AS return_id,
        'jcs-sha256-v1:' || repeat('a', 64) AS digest
)
INSERT INTO crm.operation_intents (
    account_id, company_id, actor_id, kind, subject_id, idem_key, input_digest, payload,
    available_at, state, result_ref, receipt_digest
)
SELECT account_id, company_id, actor_id, 'commerce.order.inventory', order_id,
    'return:v1:' || encode(sha256(convert_to(format(
        'request:%s:%s:%s:%s', account_id, company_id, order_id, request_ref
    ), 'UTF8')), 'hex'),
    digest, jsonb_build_object('returnStage', 'request', 'returnRequestRef', request_ref),
    clock_timestamp(), 'succeeded', return_id, digest
FROM fixture
UNION ALL
SELECT account_id, company_id, actor_id, 'commerce.order.inventory', order_id,
    'return:v1:' || encode(sha256(convert_to(format(
        'receive:%s:%s:%s:%s', account_id, company_id, order_id, return_id
    ), 'UTF8')), 'hex'),
    digest, jsonb_build_object('returnStage', 'receive', 'returnRequestRef', request_ref, 'returnId', return_id),
    clock_timestamp(), 'succeeded', return_id, digest
FROM fixture;
RESET ROLE;

SET LOCAL SESSION AUTHORIZATION crm_core_runtime;
DO $probe$
DECLARE
    aid uuid := '90000000-0000-7000-8000-000000000001';
    cid uuid := '10000000-0000-7000-8000-000000000001';
    order_id uuid := '5b000000-0000-7000-8000-000000000006';
    request_ref uuid := '5b000000-0000-7000-8000-000000000007';
    confirmed_ref uuid := '5b000000-0000-7000-8000-000000000008';
    confirmed_return uuid := '5b000000-0000-7000-8000-000000000009';
    inc text := '09000000-0000-7000-8000-000000000002';
    gen text := repeat('a', 32);
    digest text := 'jcs-sha256-v1:' || repeat('a', 64);
    k text := 'return:v1:' || encode(sha256(convert_to(
        format('request:%s:%s:%s:%s', aid, cid, order_id, request_ref), 'UTF8'
    )), 'hex');
    saved_id uuid;
BEGIN
    SELECT i.operation_id INTO STRICT saved_id
    FROM crm.enqueue_operation_intent_v1(aid, cid, 'commerce.order.inventory', order_id, k, digest,
        jsonb_build_object('returnStage', 'request', 'returnRequestRef', request_ref), NULL, inc, gen) AS i;
    PERFORM set_config('flexcrm.actor_id', '20000000-0000-7000-8000-000000000002', true);
    IF NOT EXISTS (
        SELECT FROM crm.read_commerce_order_return_v1(aid, cid, order_id, request_ref,
            'request', NULL, digest, saved_id, inc, gen) AS r
        WHERE r.operation_id = saved_id AND r.state = 'pending' AND r.return_id IS NULL
    ) THEN
        RAISE EXCEPTION 'Shared return lookup failed for the second operator';
    END IF;
    IF EXISTS (SELECT FROM crm.read_operation_intent_v1(aid, cid, 'commerce.order.inventory', saved_id, inc, gen))
       OR EXISTS (SELECT FROM crm.replay_operation_intent_v1(aid, cid, 'commerce.order.inventory', k, digest, inc, gen)) THEN
        RAISE EXCEPTION 'General carrier functions exposed the original actor operation';
    END IF;
    IF NOT EXISTS (
        SELECT FROM crm.read_commerce_order_return_v1(aid, cid, order_id, confirmed_ref,
            'receive', confirmed_return, digest, NULL, inc, gen) AS r
        WHERE r.state = 'succeeded' AND r.return_id = confirmed_return
    ) THEN
        RAISE EXCEPTION 'The second operator could not see the confirmed receipt';
    END IF;
    IF EXISTS (SELECT FROM crm.read_commerce_order_return_v1(aid, cid, uuidv7(), request_ref,
            'request', NULL, digest, NULL, inc, gen))
       OR EXISTS (SELECT FROM crm.read_commerce_order_return_v1(aid, cid, order_id, uuidv7(),
            'request', NULL, digest, NULL, inc, gen))
       OR EXISTS (SELECT FROM crm.read_commerce_order_return_v1(aid, cid, order_id, request_ref,
            'request', NULL, NULL, uuidv7(), inc, gen))
       OR EXISTS (SELECT FROM crm.read_commerce_order_return_v1(aid, cid, order_id, request_ref,
            'receive', uuidv7(), digest, NULL, inc, gen)) THEN
        RAISE EXCEPTION 'An unmatched order, ref, operation or unconfirmed receive was exposed';
    END IF;
    BEGIN
        PERFORM FROM crm.read_commerce_order_return_v1(aid, cid, order_id, request_ref,
            'request', NULL, 'jcs-sha256-v1:' || repeat('b', 64), NULL, inc, gen);
        RAISE EXCEPTION 'A conflicting return was accepted';
    EXCEPTION WHEN raise_exception THEN
        IF SQLERRM <> 'commerce_return_digest_mismatch' THEN RAISE; END IF;
    END;
    BEGIN
        PERFORM FROM crm.read_commerce_order_return_v1(aid, uuidv7(), order_id, request_ref,
            'request', NULL, digest, NULL, inc, gen);
        RAISE EXCEPTION 'A different company was accepted';
    EXCEPTION WHEN insufficient_privilege THEN
        IF SQLERRM <> 'operation_intent_scope_mismatch' THEN RAISE; END IF;
    END;
END
$probe$;
ROLLBACK;
