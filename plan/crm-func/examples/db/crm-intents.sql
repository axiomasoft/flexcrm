-- F1.11 · 2026_12_18_001011_create_crm_operation_intents.php.
-- Транзакция CRM expand под crm_core_migrator. Права Provisioning устанавливаются отдельно до допуска рантайма.
SET LOCAL ROLE crm_core_owner;
CREATE TABLE crm.operation_intents (
    operation_id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id uuid NOT NULL,
    company_id uuid NOT NULL,
    actor_id uuid NOT NULL,
    kind text NOT NULL CHECK (kind IN (
        'org.member.remove', 'commerce.stock.post', 'commerce.stock.receive', 'commerce.stock.reverse',
        'commerce.order.inventory', 'sales.campaign.deliver', 'sites.form.intake', 'sites.release.publish',
        'commerce.checkout.place', 'commerce.payment.initiate', 'commerce.payment.refund',
        'workflows.signing.dispatch', 'workflows.signing.cancel', 'workflows.signing.evidence', 'workflows.personnel.prepare'
    )),
    subject_id uuid NOT NULL,
    idem_key text COLLATE "C" NOT NULL CHECK (idem_key ~ '^[!-~]{1,128}$'),
    input_digest text COLLATE "C" NOT NULL CHECK (input_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    payload jsonb NOT NULL CHECK (jsonb_typeof(payload) = 'object' AND octet_length(payload::text) <= 16384),
    scheduled_at timestamptz CHECK (scheduled_at IS NULL OR isfinite(scheduled_at)),
    available_at timestamptz NOT NULL CHECK (isfinite(available_at)),
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'submitting', 'uncertain', 'succeeded', 'failed', 'cancelled')),
    fencing_token bigint NOT NULL DEFAULT 0 CHECK (fencing_token >= 0),
    lease_token uuid,
    lease_until timestamptz,
    result_ref uuid,
    receipt_digest text COLLATE "C" CHECK (receipt_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    error_code text COLLATE "C" CHECK (error_code ~ '^[a-z][a-z0-9_.-]{1,95}$'),
    created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    UNIQUE (account_id, company_id, kind, idem_key),
    CHECK ((lease_until IS NULL) = (lease_token IS NULL)),
    CHECK (state <> 'submitting' OR lease_token IS NOT NULL),
    CHECK (state IN ('submitting', 'uncertain') OR lease_token IS NULL),
    CHECK (state <> 'succeeded' OR receipt_digest IS NOT NULL),
    CHECK (state NOT IN ('failed', 'cancelled') OR (error_code IS NOT NULL AND receipt_digest IS NOT NULL))
);
CREATE INDEX operation_intents_ready_idx
    ON crm.operation_intents (account_id, company_id, kind, state, available_at, operation_id)
    WHERE state IN ('pending', 'uncertain');
CREATE INDEX operation_intents_expired_idx
    ON crm.operation_intents (account_id, company_id, kind, lease_until, operation_id)
    WHERE state = 'submitting';

ALTER TABLE crm.operation_intents ENABLE ROW LEVEL SECURITY;
ALTER TABLE crm.operation_intents FORCE ROW LEVEL SECURITY;
REVOKE ALL ON crm.operation_intents FROM PUBLIC, crm_core_runtime, crm_core_worker;
CREATE POLICY operation_intents_read ON crm.operation_intents FOR SELECT TO crm_core_owner USING (
    account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
);
CREATE POLICY operation_intents_insert ON crm.operation_intents FOR INSERT TO crm_core_owner WITH CHECK (
    account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
);
CREATE POLICY operation_intents_update ON crm.operation_intents FOR UPDATE TO crm_core_owner USING (
    account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
) WITH CHECK (
    account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
);

CREATE FUNCTION crm.assert_operation_intent_scope_v1(
    p_account_id uuid, p_company_id uuid, p_incarnation text, p_generation text, p_login name
) RETURNS void
LANGUAGE plpgsql SECURITY INVOKER
SET search_path = pg_catalog, crm, pg_temp
AS $function$
DECLARE
    v_account uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
    v_company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
    v_visible uuid[] := COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
BEGIN
    IF SESSION_USER IS DISTINCT FROM p_login
        OR p_account_id IS NULL OR p_account_id IS DISTINCT FROM v_account
        OR p_company_id IS NULL OR p_company_id IS DISTINCT FROM v_company
        OR (p_company_id = ANY (v_visible)) IS DISTINCT FROM true
        OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'scoped'
        OR NOT EXISTS (
            SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol = 'tenant.binding/1'
              AND b.owner_id = 'tenant-postgres' AND b.resource_ref = 'account:' || p_account_id::text
              AND b.incarnation = p_incarnation AND b.recovery_generation = p_generation
        ) THEN
        RAISE EXCEPTION 'operation_intent_scope_mismatch' USING ERRCODE = '42501';
    END IF;
END
$function$;

CREATE FUNCTION crm.enqueue_operation_intent_v1(
    p_account_id uuid, p_company_id uuid, p_kind text, p_subject_id uuid, p_key text,
    p_digest text, p_payload jsonb, p_scheduled_at timestamptz, p_incarnation text, p_generation text
) RETURNS TABLE (operation_id uuid, state text, updated_at timestamptz)
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, crm, pg_temp
AS $function$
DECLARE
    v_intent crm.operation_intents%ROWTYPE;
    v_actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_runtime');
    IF p_kind IS NULL OR p_key IS NULL OR p_key COLLATE "C" !~ '^[!-~]{1,128}$' OR v_actor IS NULL THEN
        RAISE EXCEPTION 'invalid_operation_intent' USING ERRCODE = '22023';
    END IF;
    IF NOT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(
        'crm.operation_intent:' || p_account_id::text || ':' || p_company_id::text || ':' || p_kind || ':' || p_key, 6111
    )) THEN
        RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
    END IF;
    INSERT INTO crm.operation_intents AS i (
        account_id, company_id, actor_id, kind, subject_id, idem_key, input_digest, payload, scheduled_at, available_at
    ) VALUES (
        p_account_id, p_company_id, v_actor, p_kind, p_subject_id, p_key, p_digest, p_payload, p_scheduled_at,
        COALESCE(p_scheduled_at, pg_catalog.clock_timestamp())
    ) ON CONFLICT (account_id, company_id, kind, idem_key) DO NOTHING
    RETURNING i.* INTO v_intent;
    IF NOT FOUND THEN
        SELECT i.* INTO STRICT v_intent FROM crm.operation_intents i
        WHERE i.account_id = p_account_id AND i.company_id = p_company_id AND i.kind = p_kind AND i.idem_key = p_key;
        IF v_intent.actor_id IS DISTINCT FROM v_actor OR v_intent.subject_id IS DISTINCT FROM p_subject_id
            OR v_intent.input_digest IS DISTINCT FROM p_digest OR v_intent.payload IS DISTINCT FROM p_payload
            OR v_intent.scheduled_at IS DISTINCT FROM p_scheduled_at THEN
            RAISE EXCEPTION 'idempotency_payload_mismatch' USING ERRCODE = 'P0001';
        END IF;
    END IF;
    RETURN QUERY SELECT v_intent.operation_id, v_intent.state, v_intent.updated_at;
END
$function$;

CREATE FUNCTION crm.read_operation_intent_v1(
    p_account_id uuid, p_company_id uuid, p_kind text, p_operation_id uuid, p_incarnation text, p_generation text
) RETURNS TABLE (
    operation_id uuid, subject_id uuid, state text, updated_at timestamptz,
    next_check_at timestamptz, result_ref uuid, error_code text
)
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, crm, pg_temp
AS $function$
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_runtime');
    RETURN QUERY SELECT i.operation_id, i.subject_id, i.state, i.updated_at,
        CASE WHEN i.state IN ('pending', 'uncertain') THEN GREATEST(i.available_at, i.lease_until) END,
        i.result_ref, i.error_code
    FROM crm.operation_intents i
    WHERE i.account_id = p_account_id AND i.company_id = p_company_id AND i.kind = p_kind AND i.operation_id = p_operation_id
        AND i.actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid);
END
$function$;

-- Поиск принятой операции по исходному ключу при потере ответа.
CREATE FUNCTION crm.replay_operation_intent_v1(
    p_account_id uuid, p_company_id uuid, p_kind text, p_key text, p_digest text, p_incarnation text, p_generation text
) RETURNS TABLE (
    operation_id uuid, subject_id uuid, state text, updated_at timestamptz,
    next_check_at timestamptz, result_ref uuid, error_code text
)
LANGUAGE plpgsql SECURITY DEFINER STABLE
SET search_path = pg_catalog, crm, pg_temp
AS $function$
DECLARE
    saved crm.operation_intents%ROWTYPE;
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_runtime');
    SELECT i.* INTO saved FROM crm.operation_intents i
    WHERE i.account_id=p_account_id AND i.company_id=p_company_id AND i.kind=p_kind AND i.idem_key=p_key
        AND i.actor_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id',true),'')::uuid);
    IF NOT FOUND THEN
        RETURN;
    END IF;
    IF saved.input_digest IS DISTINCT FROM p_digest THEN
        RAISE EXCEPTION 'idempotency_payload_mismatch' USING ERRCODE='P0001';
    END IF;
    RETURN QUERY SELECT saved.operation_id,saved.subject_id,saved.state,saved.updated_at,
        CASE WHEN saved.state IN ('pending','uncertain') THEN GREATEST(saved.available_at,saved.lease_until) END,
        saved.result_ref,saved.error_code;
END
$function$;

CREATE FUNCTION crm.claim_operation_intents_v1(
    p_account_id uuid, p_company_id uuid, p_kind text, p_state text, p_limit integer,
    p_ttl_seconds integer, p_incarnation text, p_generation text
) RETURNS TABLE (
    operation_id uuid, subject_id uuid, actor_id uuid, input_digest text, payload jsonb, state text,
    lease_token uuid, fencing_token bigint, lease_until timestamptz
)
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, crm, pg_temp
AS $function$
DECLARE
    v_now timestamptz := pg_catalog.clock_timestamp();
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_worker');
    IF p_kind IS NULL OR p_state IS NULL OR p_state NOT IN ('pending', 'uncertain')
        OR p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 100
        OR p_ttl_seconds IS NULL OR p_ttl_seconds NOT BETWEEN 1 AND 60 THEN
        RAISE EXCEPTION 'invalid_operation_intent_claim' USING ERRCODE = '22023';
    END IF;
    RETURN QUERY WITH candidates AS (
        SELECT i.operation_id FROM crm.operation_intents i
        WHERE i.account_id = p_account_id AND i.company_id = p_company_id AND i.kind = p_kind
          AND i.state = p_state AND i.available_at <= v_now AND (i.lease_until IS NULL OR i.lease_until <= v_now)
        ORDER BY i.available_at, i.operation_id LIMIT p_limit FOR UPDATE SKIP LOCKED
    ) UPDATE crm.operation_intents i
        SET state = CASE WHEN p_state = 'pending' THEN 'submitting' ELSE 'uncertain' END,
            lease_token = pg_catalog.uuidv7(), fencing_token = i.fencing_token + 1,
            lease_until = v_now + pg_catalog.make_interval(secs => p_ttl_seconds), updated_at = v_now
        FROM candidates c WHERE i.operation_id = c.operation_id
        RETURNING i.operation_id, i.subject_id, i.actor_id, i.input_digest, i.payload, i.state,
            i.lease_token, i.fencing_token, i.lease_until;
END
$function$;

CREATE FUNCTION crm.recover_operation_intents_v1(
    p_account_id uuid, p_company_id uuid, p_kind text, p_limit integer, p_incarnation text, p_generation text
) RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, crm, pg_temp
AS $function$
DECLARE
    v_now timestamptz := pg_catalog.clock_timestamp();
    v_count integer;
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_worker');
    IF p_kind IS NULL OR p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 100 THEN
        RAISE EXCEPTION 'invalid_operation_intent_recover' USING ERRCODE = '22023';
    END IF;
    WITH expired AS (
        SELECT i.operation_id FROM crm.operation_intents i
        WHERE i.account_id = p_account_id AND i.company_id = p_company_id AND i.kind = p_kind
          AND i.state = 'submitting' AND i.lease_until <= v_now
        ORDER BY i.lease_until, i.operation_id LIMIT p_limit FOR UPDATE SKIP LOCKED
    ) UPDATE crm.operation_intents i
        SET state = 'uncertain', available_at = v_now, updated_at = v_now,
            lease_token = NULL, lease_until = NULL, error_code = 'operation.lease_expired'
        FROM expired e WHERE i.operation_id = e.operation_id;
    GET DIAGNOSTICS v_count = ROW_COUNT;
    RETURN v_count;
END
$function$;

CREATE FUNCTION crm.settle_operation_intent_v1(
    p_account_id uuid, p_company_id uuid, p_kind text, p_operation_id uuid, p_expected_state text,
    p_lease_token uuid, p_fence bigint, p_state text, p_result_ref uuid, p_receipt_digest text,
    p_error_code text, p_retry_delay_seconds integer, p_incarnation text, p_generation text
) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, crm, pg_temp
AS $function$
DECLARE
    v_lease_until timestamptz;
    v_now timestamptz;
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_worker');
    IF p_expected_state IS NULL OR p_expected_state NOT IN ('submitting', 'uncertain')
        OR p_state IS NULL OR p_state NOT IN ('uncertain', 'succeeded', 'failed', 'cancelled')
        OR (p_state = 'uncertain' AND (p_retry_delay_seconds IS NULL OR p_retry_delay_seconds NOT BETWEEN 1 AND 86400))
        OR (p_state <> 'uncertain' AND p_retry_delay_seconds IS NOT NULL) THEN
        RAISE EXCEPTION 'invalid_operation_intent_outcome' USING ERRCODE = '22023';
    END IF;
    SELECT i.lease_until INTO v_lease_until FROM crm.operation_intents i
    WHERE i.account_id = p_account_id AND i.company_id = p_company_id AND i.kind = p_kind
      AND i.operation_id = p_operation_id AND i.state = p_expected_state
      AND i.lease_token = p_lease_token AND i.fencing_token = p_fence
    FOR UPDATE NOWAIT;
    v_now := pg_catalog.clock_timestamp();
    IF v_lease_until IS NULL OR v_lease_until <= v_now THEN
        RETURN false;
    END IF;
    UPDATE crm.operation_intents i
       SET state = p_state, lease_token = NULL, lease_until = NULL, updated_at = v_now,
           result_ref = p_result_ref, receipt_digest = p_receipt_digest, error_code = p_error_code,
           available_at = v_now + pg_catalog.make_interval(secs => COALESCE(p_retry_delay_seconds, 0))
     WHERE i.operation_id = p_operation_id;
    RETURN FOUND;
END
$function$;

REVOKE ALL ON FUNCTION crm.assert_operation_intent_scope_v1(uuid, uuid, text, text, name) FROM PUBLIC;
REVOKE ALL ON FUNCTION crm.enqueue_operation_intent_v1(uuid, uuid, text, uuid, text, text, jsonb, timestamptz, text, text) FROM PUBLIC;
REVOKE ALL ON FUNCTION crm.read_operation_intent_v1(uuid, uuid, text, uuid, text, text) FROM PUBLIC;
REVOKE ALL ON FUNCTION crm.replay_operation_intent_v1(uuid,uuid,text,text,text,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION crm.replay_operation_intent_v1(uuid,uuid,text,text,text,text,text) TO crm_core_runtime;
REVOKE ALL ON FUNCTION crm.claim_operation_intents_v1(uuid, uuid, text, text, integer, integer, text, text) FROM PUBLIC;
REVOKE ALL ON FUNCTION crm.recover_operation_intents_v1(uuid, uuid, text, integer, text, text) FROM PUBLIC;
REVOKE ALL ON FUNCTION crm.settle_operation_intent_v1(uuid, uuid, text, uuid, text, uuid, bigint, text, uuid, text, text, integer, text, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION crm.enqueue_operation_intent_v1(uuid, uuid, text, uuid, text, text, jsonb, timestamptz, text, text),
    crm.read_operation_intent_v1(uuid, uuid, text, uuid, text, text) TO crm_core_runtime;
GRANT EXECUTE ON FUNCTION crm.claim_operation_intents_v1(uuid, uuid, text, text, integer, integer, text, text),
    crm.recover_operation_intents_v1(uuid, uuid, text, integer, text, text),
    crm.settle_operation_intent_v1(uuid, uuid, text, uuid, text, uuid, bigint, text, uuid, text, text, integer, text, text)
    TO crm_core_worker;
RESET ROLE;
