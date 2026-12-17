-- F5.1. Транзакция Feed expand под feed_migrator. Права Provisioning устанавливаются отдельно до допуска рантайма.
SET LOCAL ROLE feed_owner;
-- F5.1: очередь владельца, отдельная от общей нефильтруемой carrier queue.
CREATE TABLE feed.publication_intents (
    account_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    company_id uuid,
    origin_company_id uuid NOT NULL,
    scope_kind text NOT NULL CHECK (scope_kind IN ('company','holding')),
    surface_kind text NOT NULL CHECK (surface_kind IN ('company.feed','holding.feed','group.feed','dept.feed')),
    surface_target_id uuid NOT NULL,
    department_path ext.ltree,
    actor_id uuid NOT NULL,
    idempotency_key varchar(128) NOT NULL CHECK (length(btrim(idempotency_key)) > 0),
    post_id uuid NOT NULL,
    input_digest bytea NOT NULL CHECK (octet_length(input_digest) = 32),
    payload_ciphertext bytea CHECK (octet_length(payload_ciphertext) BETWEEN 1 AND 262144),
    payload_key_version varchar(96) COLLATE "C" CHECK (payload_key_version ~ '^[A-Za-z0-9._:-]{1,96}$'),
    operation_id uuid NOT NULL,
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','submitting','uncertain','published','failed','cancelled')),
    available_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    lease_token uuid,
    lease_expires_at timestamptz,
    lease_incarnation text,
    lease_generation text,
    fencing_token bigint NOT NULL DEFAULT 0 CHECK (fencing_token >= 0),
    package_post_id uuid,
    error_code varchar(96),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, id),
    UNIQUE (account_id, operation_id),
    UNIQUE (account_id, post_id),
    UNIQUE NULLS NOT DISTINCT (account_id, company_id, actor_id, idempotency_key),
    CHECK ((scope_kind = 'holding') = (company_id IS NULL)),
    CHECK (company_id IS NULL OR company_id=origin_company_id),
    CHECK ((surface_kind='holding.feed')=(company_id IS NULL)),
    CHECK (surface_kind<>'holding.feed' OR surface_target_id=account_id),
    CHECK (surface_kind<>'company.feed' OR surface_target_id=company_id),
    CHECK ((surface_kind='dept.feed')=(department_path IS NOT NULL)),
    CHECK ((payload_ciphertext IS NULL) = (payload_key_version IS NULL)),
    CHECK (state NOT IN ('pending','submitting','uncertain') OR payload_ciphertext IS NOT NULL),
    CHECK (num_nonnulls(lease_token,lease_expires_at,lease_incarnation,lease_generation) IN (0,4)),
    CHECK (state <> 'submitting' OR lease_token IS NOT NULL),
    CHECK (lease_token IS NULL OR (state IN ('submitting','uncertain') AND fencing_token > 0)),
    CHECK ((state = 'published') = (package_post_id IS NOT NULL))
);
CREATE INDEX publication_intents_pending_idx ON feed.publication_intents (account_id,origin_company_id,company_id,available_at,id) WHERE state='pending';
CREATE INDEX publication_intents_uncertain_idx ON feed.publication_intents (account_id,origin_company_id,company_id,available_at,id) WHERE state='uncertain';
CREATE INDEX publication_intents_lease_idx ON feed.publication_intents (account_id,origin_company_id,company_id,lease_expires_at,id) WHERE lease_token IS NOT NULL;

ALTER TABLE feed.publication_intents ENABLE ROW LEVEL SECURITY;
ALTER TABLE feed.publication_intents FORCE ROW LEVEL SECURITY;
REVOKE ALL ON feed.publication_intents FROM PUBLIC;

-- Активная компания нужна даже для холдинга; NULL в строке обозначает поверхность.
CREATE FUNCTION feed.publication_context_valid_v1() RETURNS boolean
LANGUAGE sql STABLE SECURITY INVOKER SET search_path=pg_catalog,feed,pg_temp
BEGIN ATOMIC
    SELECT COALESCE(current_setting('flexcrm.company_mode',true) IN ('scoped','holding_all')
        AND NULLIF(current_setting('flexcrm.company_id',true),'')::uuid=ANY(
            COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),'')::uuid[],ARRAY[]::uuid[])),false);
END;
REVOKE ALL ON FUNCTION feed.publication_context_valid_v1() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.publication_context_valid_v1() TO feed_runtime,feed_worker;

-- NULL возвращается только для проверенного holding_all; пустой или неверный GUC — отказ.
CREATE FUNCTION feed.assert_publication_worker_scope_v1() RETURNS uuid
LANGUAGE plpgsql STABLE SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
AS $scope$
DECLARE
    aid uuid := NULLIF(current_setting('flexcrm.account_id',true),'')::uuid;
    cid uuid := NULLIF(current_setting('flexcrm.company_id',true),'')::uuid;
    mode text := NULLIF(current_setting('flexcrm.company_mode',true),'');
    visible uuid[] := COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),'')::uuid[],ARRAY[]::uuid[]);
BEGIN
    IF SESSION_USER <> 'feed_worker' OR aid IS NULL OR cid IS NULL
        OR (cid=ANY(visible)) IS DISTINCT FROM true
        OR mode IS NULL OR mode NOT IN ('scoped','holding_all')
        OR NOT EXISTS (
            SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol='tenant.binding/1'
                AND b.owner_id='tenant-postgres' AND b.resource_ref='account:'||aid::text
                AND b.incarnation= current_setting('feed.publication_incarnation',true)
                AND b.recovery_generation=current_setting('feed.publication_recovery_generation',true)
        ) THEN
        RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE='42501';
    END IF;
    RETURN CASE WHEN mode='scoped' THEN cid END;
END
$scope$;
REVOKE ALL ON FUNCTION feed.assert_publication_worker_scope_v1() FROM PUBLIC;

CREATE POLICY publication_owner_read ON feed.publication_intents FOR SELECT TO feed_owner USING (
    account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND origin_company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
    AND (SELECT feed.publication_context_valid_v1())
    AND ((SESSION_USER = 'feed_worker'
        AND (SELECT current_setting('flexcrm.company_mode',true)) IN ('scoped','holding_all')
        AND company_id IS NOT DISTINCT FROM
        (SELECT CASE WHEN current_setting('flexcrm.company_mode',true)='scoped'
            THEN NULLIF(current_setting('flexcrm.company_id',true),'')::uuid END)) OR (
        SESSION_USER = 'feed_runtime'
        AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
        AND ((company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
              AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) IN ('scoped','holding_all'))
            OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'))
    ))
);
CREATE POLICY publication_owner_write ON feed.publication_intents FOR UPDATE TO feed_owner USING (
    SESSION_USER = 'feed_worker' AND account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND origin_company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
    AND (SELECT feed.publication_context_valid_v1())
    AND company_id IS NOT DISTINCT FROM (SELECT CASE WHEN current_setting('flexcrm.company_mode',true)='scoped'
        THEN NULLIF(current_setting('flexcrm.company_id',true),'')::uuid END)
) WITH CHECK (
    SESSION_USER = 'feed_worker' AND account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND origin_company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
    AND (SELECT feed.publication_context_valid_v1())
    AND company_id IS NOT DISTINCT FROM (SELECT CASE WHEN current_setting('flexcrm.company_mode',true)='scoped'
        THEN NULLIF(current_setting('flexcrm.company_id',true),'')::uuid END)
);
CREATE POLICY publication_runtime_insert ON feed.publication_intents FOR INSERT TO feed_owner WITH CHECK (
    SESSION_USER = 'feed_runtime' AND
    account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND origin_company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
    AND (SELECT feed.publication_context_valid_v1())
    AND EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol='tenant.binding/1'
        AND b.owner_id='tenant-postgres' AND b.resource_ref = 'account:'||publication_intents.account_id::text)
    AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
    AND ((company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
         AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) IN ('scoped','holding_all')
         AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]))
        OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'))
    AND state='pending' AND lease_token IS NULL AND fencing_token=0
);

CREATE FUNCTION feed.enqueue_publication_intent_v1(
    p_company uuid, p_key varchar, p_post uuid, p_digest bytea,
    p_payload_ciphertext bytea, p_payload_key_version varchar, p_operation uuid,
    p_surface text DEFAULT NULL, p_target uuid DEFAULT NULL, p_department_path ext.ltree DEFAULT NULL
) RETURNS TABLE (operation_id uuid, post_id uuid, state text)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
AS $enqueue$
DECLARE
    aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
    actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
    active_company uuid := NULLIF(current_setting('flexcrm.company_id',true),'')::uuid;
    surface text := COALESCE(p_surface,CASE WHEN p_company IS NULL THEN 'holding.feed' ELSE 'company.feed' END);
    target uuid := COALESCE(p_target,CASE surface WHEN 'company.feed' THEN p_company WHEN 'holding.feed' THEN aid END);
    saved feed.publication_intents%ROWTYPE;
BEGIN
    IF NOT feed.publication_context_valid_v1() THEN
        RAISE EXCEPTION 'publication_context_denied' USING ERRCODE='42501';
    END IF;
    IF NOT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(
        'feed.publication_intent:' || aid::text || ':' || COALESCE(p_company::text,'holding')
            || ':' || actor::text || ':' || p_key, 6151
    )) THEN
        RAISE EXCEPTION 'publication_in_progress' USING ERRCODE='55P03';
    END IF;
    INSERT INTO feed.publication_intents AS i (account_id,company_id,origin_company_id,scope_kind,surface_kind,surface_target_id,department_path,actor_id,
        idempotency_key,post_id,input_digest,payload_ciphertext,payload_key_version,operation_id)
    VALUES (aid,p_company,active_company,CASE WHEN p_company IS NULL THEN 'holding' ELSE 'company' END,surface,target,p_department_path,actor,p_key,p_post,
        p_digest,p_payload_ciphertext,p_payload_key_version,p_operation)
    ON CONFLICT (account_id,company_id,actor_id,idempotency_key) DO NOTHING
    RETURNING i.* INTO saved;
    IF NOT FOUND THEN
        SELECT i.* INTO saved FROM feed.publication_intents i
        WHERE i.account_id=aid AND i.company_id IS NOT DISTINCT FROM p_company AND i.origin_company_id=active_company
            AND i.actor_id=actor AND i.idempotency_key=p_key;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'publication_context_denied' USING ERRCODE='42501';
        END IF;
        IF saved.input_digest IS DISTINCT FROM p_digest OR saved.surface_kind IS DISTINCT FROM surface
            OR saved.surface_target_id IS DISTINCT FROM target
            OR saved.department_path::text IS DISTINCT FROM p_department_path::text THEN
            RAISE EXCEPTION 'publication_input_digest_mismatch' USING ERRCODE='22023';
        END IF;
    END IF;
    RETURN QUERY SELECT saved.operation_id,saved.post_id,saved.state;
END
$enqueue$;
REVOKE ALL ON FUNCTION feed.enqueue_publication_intent_v1(uuid,varchar,uuid,bytea,bytea,varchar,uuid,text,uuid,ext.ltree) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.enqueue_publication_intent_v1(uuid,varchar,uuid,bytea,bytea,varchar,uuid,text,uuid,ext.ltree) TO feed_runtime;

CREATE FUNCTION feed.read_publication_intent_v1(p_operation uuid)
RETURNS TABLE (operation_id uuid, post_id uuid, state text, error_code varchar)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
BEGIN ATOMIC
    SELECT i.operation_id, i.post_id, i.state, i.error_code FROM feed.publication_intents i
    WHERE i.operation_id=p_operation AND i.actor_id=(SELECT NULLIF(current_setting('flexcrm.actor_id',true),'')::uuid)
        AND i.origin_company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
        AND (SELECT feed.publication_context_valid_v1())
        AND (i.company_id = ANY ((SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            OR (i.company_id IS NULL AND (SELECT current_setting('flexcrm.company_mode', true))='holding_all'))
        AND EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol='tenant.binding/1'
            AND b.owner_id='tenant-postgres' AND b.resource_ref='account:'||i.account_id::text);
END;
REVOKE ALL ON FUNCTION feed.read_publication_intent_v1(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.read_publication_intent_v1(uuid) TO feed_runtime;

CREATE FUNCTION feed.claim_publication_intent_v1(p_lease_seconds integer DEFAULT 30)
RETURNS SETOF feed.publication_intents LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
AS $claim$
DECLARE
    aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
    company_scope uuid := feed.assert_publication_worker_scope_v1();
    active_company uuid := NULLIF(current_setting('flexcrm.company_id',true),'')::uuid;
    incarnation text := current_setting('feed.publication_incarnation',true);
    generation text := current_setting('feed.publication_recovery_generation',true);
    claim_time timestamptz := clock_timestamp();
BEGIN
    -- Неопределённый исход после истечения аренды никогда не возвращается в pending.
    WITH expired AS (
        SELECT i.id FROM feed.publication_intents i WHERE i.account_id=aid
            AND i.origin_company_id=active_company AND i.company_id IS NOT DISTINCT FROM company_scope
            AND i.state IN ('submitting','uncertain')
            AND i.lease_token IS NOT NULL AND (i.lease_expires_at<=claim_time
                OR i.lease_incarnation IS DISTINCT FROM incarnation OR i.lease_generation IS DISTINCT FROM generation)
        ORDER BY i.lease_expires_at,i.id LIMIT 100 FOR UPDATE SKIP LOCKED
    )
    UPDATE feed.publication_intents i SET state='uncertain', lease_token=NULL, lease_expires_at=NULL,
        lease_incarnation=NULL, lease_generation=NULL, updated_at=claim_time
    FROM expired e WHERE i.account_id=aid AND i.id=e.id;
    RETURN QUERY WITH available AS (
        SELECT i.id FROM feed.publication_intents i WHERE i.account_id=aid AND i.origin_company_id=active_company
            AND i.company_id IS NOT DISTINCT FROM company_scope AND i.state IN ('pending','uncertain')
            AND i.available_at<=claim_time AND (i.lease_expires_at IS NULL OR i.lease_expires_at<=claim_time)
        ORDER BY i.available_at,i.id LIMIT 1 FOR UPDATE SKIP LOCKED
    ) UPDATE feed.publication_intents i
        SET state=CASE i.state WHEN 'pending' THEN 'submitting' ELSE 'uncertain' END,
            lease_token=uuidv7(), lease_expires_at=claim_time+make_interval(secs=>least(greatest(coalesce(p_lease_seconds,30),1),120)),
            lease_incarnation=incarnation, lease_generation=generation,
            fencing_token=i.fencing_token+1, updated_at=claim_time
    FROM available v WHERE i.account_id=aid AND i.id=v.id RETURNING i.*;
END
$claim$;
REVOKE ALL ON FUNCTION feed.claim_publication_intent_v1(integer) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.claim_publication_intent_v1(integer) TO feed_worker;

CREATE FUNCTION feed.complete_publication_intent_v1(
    p_id uuid,p_token uuid,p_fence bigint,p_state text,p_package_post_id uuid,p_error_code varchar
) RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
AS $complete$
DECLARE
    aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
    company_scope uuid := feed.assert_publication_worker_scope_v1();
    active_company uuid := NULLIF(current_setting('flexcrm.company_id',true),'')::uuid;
BEGIN
    IF p_state IS NULL OR p_state NOT IN ('published','uncertain','failed','cancelled') THEN
        RAISE EXCEPTION 'invalid publication outcome' USING ERRCODE='22023';
    END IF;
    WITH target AS (
        SELECT i.id FROM feed.publication_intents i WHERE i.account_id=aid AND i.id=p_id AND i.origin_company_id=active_company
            AND i.company_id IS NOT DISTINCT FROM company_scope
            AND i.lease_incarnation=current_setting('feed.publication_incarnation',true)
            AND i.lease_generation=current_setting('feed.publication_recovery_generation',true)
            AND i.state IN ('submitting','uncertain') AND i.lease_token=p_token AND i.fencing_token=p_fence
            AND i.lease_expires_at>clock_timestamp()
            AND (p_state <> 'published' OR EXISTS (
                SELECT FROM feed.post_meta p JOIN feed.stream_entries s ON s.post_id=p.post_id
                    AND s.company_id IS NOT DISTINCT FROM p.company_id
                JOIN feed.backend_bindings b ON b.canonical_id=p.post_id AND b.company_id IS NOT DISTINCT FROM p.company_id
                    AND b.entity_kind='post' AND b.driver='sockit' AND b.external_id=p_package_post_id::text
                WHERE p.post_id=i.post_id AND p.company_id IS NOT DISTINCT FROM i.company_id AND p.author_id=i.actor_id
                    AND p.surface_kind=i.surface_kind AND p.surface_target_id=i.surface_target_id
                    AND p.dept_path::text IS NOT DISTINCT FROM i.department_path::text
            )) FOR NO KEY UPDATE NOWAIT
    ) UPDATE feed.publication_intents i SET state=p_state, package_post_id=p_package_post_id, error_code=p_error_code,
        lease_token=NULL,lease_expires_at=NULL,lease_incarnation=NULL,lease_generation=NULL,updated_at=clock_timestamp(),
        available_at=CASE WHEN p_state='uncertain' THEN clock_timestamp()+interval '30 seconds' ELSE i.available_at END
    FROM target t WHERE i.account_id=aid AND i.id=t.id;
    RETURN FOUND;
END
$complete$;
REVOKE ALL ON FUNCTION feed.complete_publication_intent_v1(uuid,uuid,bigint,text,uuid,varchar) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.complete_publication_intent_v1(uuid,uuid,bigint,text,uuid,varchar) TO feed_worker;
RESET ROLE;
