# Миграции по карточкам

[Порядок выкладки и возврата](../../specs/data/rollout.md) · [Границы данных](../../specs/data/tables.md) · [Эксперимент PostgreSQL](../db/README.md)

Здесь собраны фрагменты [expand.sql](../db/expand.sql), включённых им файлов и отдельная [проба возврата F7.3](../contracts/order-return.sql). Номера строк относятся к соответствующему исходнику. Для воспроизведения использовать полный изолированный replay с проверкой БД, ролей и политик. Фрагменты не запускаются отдельно. В продукте применять версионированную миграцию только владельца и обновлять манифест. Старый читатель работает до снятия N−1. Возврат приложения сохраняет строки, журнал и спорные исходы.

[F1.10](#f1-10) · [F1.11](#f1-11) · [F2.2](#f2-2) · [F2.3](#f2-3) · [F2.4](#f2-4) · [F3.1](#f3-1) · [F3.4](#f3-4) · [F3.6](#f3-6) · [F4.2](#f4-2) · [F5.1](#f5-1) · [F7.2](#f7-2) · [F7.3](#f7-3) · [F7.4](#f7-4) · [F7.5](#f7-5) · [F7.7](#f7-7) · [F8.1](#f8-1) · [F8.2](#f8-2) · [F8.3](#f8-3) · [F8.5](#f8-5) · [F9.1](#f9-1) · [F9.2](#f9-2) · [F9.3](#f9-3) · [F9.5](#f9-5) · [F9.6](#f9-6)

<a name="f1-10"></a>

## F1.10 · Пригласить сотрудника и завершить доступ в компании

[Карточка F1.10](../../phases/phase-01-foundation/F1.10.md) · [Критерии](../../phases/phase-01-foundation/F1.10.md#accept) · [Зависимости и контракты](../../specs/trace/F01.md#f1-10)

Владелец · Контур Organization

- `apps/crm/database/migrations/2026_12_18_001059_scope_company_member_removal.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

Для org.company_members меняется разрешённый путь изменения через функцию. Состав столбцов сохраняется.

**`org.remove_company_member_v1`** · [org-member-removal.sql](../db/org-member-removal.sql) · строки 1–105

```sql
-- F1.10 — 2026_12_18_001059_scope_company_member_removal.php.
-- Узкий доступ к tenant binding устанавливается в F1.11 перед этой миграцией.
-- Worker принимает авторизованную команду Organization и перепроверяет решение Access.
-- Доступ к definer из обычного HTTP runtime закрыт, включая подставленный GUC.
-- Приглашение, возобновление членства, снятие членства и аккаунтный revoke берут
-- одинаковый xact lock до любых изменений. Владелец Access применяет итог своей операцией.
SET LOCAL ROLE crm_core_owner;
CREATE POLICY remove_company_member_target_read ON org.company_members
    FOR SELECT TO crm_core_owner USING (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.membership_remove_user', true), '')::uuid)
    );
CREATE POLICY remove_company_member_active_update ON org.company_members
    FOR UPDATE TO crm_core_owner USING (
        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
        AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.membership_remove_user', true), '')::uuid)
    ) WITH CHECK (
        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
        AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.membership_remove_user', true), '')::uuid)
        AND deleted_at IS NOT NULL
    );

CREATE POLICY remove_company_member_owner_role ON access.roles FOR SELECT TO crm_core_owner USING (
    account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
    AND is_system AND azguard_panel = 'crm' AND code = 'company_owner'
    AND NOT is_archived AND deleted_at IS NULL
    AND (company_id IS NULL OR company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
);

CREATE FUNCTION org.remove_company_member_v1(
    p_company_id uuid, p_user_id uuid, p_access_epoch bigint,
    p_incarnation text, p_recovery_generation text
)
RETURNS TABLE (membership_closed boolean, account_revoked boolean, revocation_epoch bigint, seat_allocation_ref uuid)
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, org, pg_temp
AS $removal$
DECLARE
    v_account uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
    v_company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
    v_actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
    v_visible uuid[] := COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
    v_previous_target text := COALESCE(current_setting('flexcrm.membership_remove_user', true), '');
    v_target org.users%ROWTYPE;
    v_last boolean;
BEGIN
    IF SESSION_USER <> 'crm_core_worker' OR v_account IS NULL OR v_company IS NULL OR v_actor IS NULL OR p_user_id IS NULL
        OR p_company_id IS DISTINCT FROM v_company OR NOT (v_company = ANY(v_visible))
        OR NOT EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol = 'tenant.binding/1'
            AND b.owner_id = 'tenant-postgres' AND b.resource_ref = 'account:' || v_account::text
            AND b.incarnation = p_incarnation AND b.recovery_generation = p_recovery_generation) THEN
        RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
    END IF;
    IF NOT pg_try_advisory_xact_lock(hashtextextended('org:member-removal:' || v_account::text, 6101)) THEN
        RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
    END IF;
    -- Совпадает с блокировкой штатного guard от снятия последнего владельца Access.
    IF NOT pg_try_advisory_xact_lock(hashtextextended('acc:owner_lockout:' || v_company::text, 6201)) THEN
        RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
    END IF;
    IF NOT EXISTS (SELECT FROM access.epoch_fence f WHERE f.company_id = v_company AND f.principal_type = 'user'
        AND f.principal_id = v_actor AND f.access_epoch = p_access_epoch FOR SHARE NOWAIT) THEN
        RAISE EXCEPTION 'authorization_changed' USING ERRCODE = '42501';
    END IF;
    -- Прежде чем открыть агрегат для служебной роли, подтвердить активную пару в видимой области.
    IF NOT EXISTS (SELECT FROM org.company_members m WHERE m.company_id = v_company
        AND m.user_id = p_user_id AND m.deleted_at IS NULL) THEN
        RAISE EXCEPTION 'resource_not_found' USING ERRCODE = 'P0002';
    END IF;
    SELECT u.* INTO STRICT v_target FROM org.users u WHERE u.id = p_user_id AND u.deleted_at IS NULL FOR UPDATE NOWAIT;
    -- is_company_owner в org.users относится к аккаунту. Для этого запрета
    -- проверяются живые бессрочные назначения владельца именно в целевой компании.
    IF EXISTS (SELECT FROM access.user_role_assignments a JOIN access.roles r ON r.id = a.role_id
        WHERE a.company_id = v_company AND a.principal_type = 'user' AND a.principal_id = p_user_id
          AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > statement_timestamp())
          AND r.is_system AND r.code = 'company_owner' AND r.azguard_panel = 'crm'
          AND NOT r.is_archived AND r.deleted_at IS NULL)
        AND NOT EXISTS (SELECT FROM access.user_role_assignments a JOIN access.roles r ON r.id = a.role_id
            JOIN org.company_members m ON m.company_id = a.company_id AND m.user_id = a.principal_id AND m.deleted_at IS NULL
            JOIN org.users u ON u.id = m.user_id AND u.deleted_at IS NULL AND u.status = 'active' AND u.seat_state = 'active'
            WHERE a.company_id = v_company AND a.principal_type = 'user' AND a.principal_id <> p_user_id
              AND a.revoked_at IS NULL AND a.expires_at IS NULL
              AND r.is_system AND r.code = 'company_owner' AND r.azguard_panel = 'crm'
              AND NOT r.is_archived AND r.deleted_at IS NULL) THEN
        RAISE EXCEPTION 'lockout_prevented.last_company_owner' USING ERRCODE = 'P0001';
    END IF;
    PERFORM set_config('flexcrm.membership_remove_user', p_user_id::text, true);
    UPDATE org.company_members m SET deleted_at = clock_timestamp(), is_default = false
    WHERE m.company_id = v_company AND m.user_id = p_user_id AND m.deleted_at IS NULL;
    IF NOT FOUND THEN RAISE EXCEPTION 'resource_not_found' USING ERRCODE = 'P0002'; END IF;
    -- Отсутствие соседней компании в visible_company_ids не влияет на решение.
    v_last := NOT EXISTS (SELECT FROM org.company_members m WHERE m.user_id = p_user_id AND m.deleted_at IS NULL);
    PERFORM set_config('flexcrm.membership_remove_user', v_previous_target, true);
    IF v_last THEN
        UPDATE org.users u SET status = 'removed', seat_state = 'deactivated',
            revocation_epoch = u.revocation_epoch + 1, updated_at = clock_timestamp()
        WHERE u.id = p_user_id RETURNING u.revocation_epoch INTO v_target.revocation_epoch;
    END IF;
    RETURN QUERY SELECT true, v_last, v_target.revocation_epoch,
        CASE WHEN v_last THEN v_target.seat_allocation_ref ELSE NULL::uuid END;
END
$removal$;
REVOKE ALL ON FUNCTION org.remove_company_member_v1(uuid, uuid, bigint, text, text) FROM PUBLIC, crm_core_runtime;
GRANT EXECUTE ON FUNCTION org.remove_company_member_v1(uuid, uuid, bigint, text, text) TO crm_core_worker;
RESET ROLE;
```

<a name="f1-11"></a>

## F1.11 · Изолировать очередь новых операций CRM

[Карточка F1.11](../../phases/phase-01-foundation/F1.11.md) · [Критерии](../../phases/phase-01-foundation/F1.11.md#accept) · [Зависимости и контракты](../../specs/trace/F01.md#f1-11)

Владелец · CRM

- `apps/crm/database/migrations/2026_12_18_001011_create_crm_operation_intents.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`crm.operation_intents`** · [crm-intents.sql](../db/crm-intents.sql) · строки 1–328

```sql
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
    origin_incarnation text NOT NULL,
    origin_generation text NOT NULL,
    lease_incarnation text,
    lease_generation text,
    reconciliation_attempts integer NOT NULL DEFAULT 0 CHECK (reconciliation_attempts >= 0),
    parked_at timestamptz,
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
    CHECK ((lease_incarnation IS NULL) = (lease_token IS NULL)),
    CHECK ((lease_generation IS NULL) = (lease_token IS NULL)),
    CHECK (parked_at IS NULL OR (state = 'uncertain' AND lease_token IS NULL)),
    CHECK (state <> 'submitting' OR lease_token IS NOT NULL),
    CHECK (state IN ('submitting', 'uncertain') OR lease_token IS NULL),
    CHECK (state <> 'succeeded' OR receipt_digest IS NOT NULL),
    CHECK (state NOT IN ('failed', 'cancelled') OR (error_code IS NOT NULL AND receipt_digest IS NOT NULL))
);
CREATE INDEX operation_intents_ready_idx
    ON crm.operation_intents (account_id, company_id, kind, state, available_at, operation_id)
    WHERE state IN ('pending', 'uncertain') AND parked_at IS NULL;
CREATE INDEX operation_intents_expired_idx
    ON crm.operation_intents (account_id, company_id, kind, lease_until, operation_id)
    WHERE state IN ('submitting', 'uncertain') AND lease_token IS NOT NULL;

ALTER TABLE crm.operation_intents ENABLE ROW LEVEL SECURITY;
ALTER TABLE crm.operation_intents FORCE ROW LEVEL SECURITY;
REVOKE ALL ON crm.operation_intents FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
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
        OR v_visible IS DISTINCT FROM ARRAY[p_company_id]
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
        account_id, company_id, actor_id, kind, subject_id, idem_key, input_digest, payload, scheduled_at,
        origin_incarnation, origin_generation, available_at
    ) VALUES (
        p_account_id, p_company_id, v_actor, p_kind, p_subject_id, p_key, p_digest, p_payload, p_scheduled_at,
        p_incarnation, p_generation, COALESCE(p_scheduled_at, pg_catalog.clock_timestamp())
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
        CASE WHEN i.parked_at IS NULL AND i.state IN ('pending', 'uncertain') THEN GREATEST(i.available_at, i.lease_until) END,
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
        CASE WHEN saved.parked_at IS NULL AND saved.state IN ('pending','uncertain') THEN GREATEST(saved.available_at,saved.lease_until) END,
        saved.result_ref,saved.error_code;
END
$function$;

CREATE FUNCTION crm.claim_operation_intents_v1(
    p_account_id uuid, p_company_id uuid, p_kind text, p_state text, p_limit integer,
    p_ttl_seconds integer, p_incarnation text, p_generation text
) RETURNS TABLE (
    operation_id uuid, subject_id uuid, actor_id uuid, input_digest text, payload jsonb, state text,
    lease_token uuid, fencing_token bigint, lease_until timestamptz,
    reconcile_only boolean, reconciliation_attempts integer
)
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, crm, pg_temp
AS $function$
DECLARE
    v_now timestamptz := pg_catalog.clock_timestamp();
    v_attempts integer := COALESCE(NULLIF(current_setting('flexcrm.crm_reconciliation_limit', true), '')::integer, 10);
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_worker');
    IF v_attempts < 1 OR p_kind IS NULL OR p_state IS NULL OR p_state NOT IN ('pending', 'uncertain')
        OR p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 100
        OR p_ttl_seconds IS NULL OR p_ttl_seconds NOT BETWEEN 1 AND 60 THEN
        RAISE EXCEPTION 'invalid_operation_intent_claim' USING ERRCODE = '22023';
    END IF;
    RETURN QUERY WITH candidates AS (
        SELECT i.operation_id FROM crm.operation_intents i
        WHERE i.account_id = p_account_id AND i.company_id = p_company_id AND i.kind = p_kind
          AND i.state = p_state AND i.available_at <= v_now AND i.parked_at IS NULL
          AND (i.lease_until IS NULL OR i.lease_until <= v_now)
          AND (p_state <> 'pending' OR (i.origin_incarnation = p_incarnation AND i.origin_generation = p_generation))
          AND (p_state <> 'uncertain' OR i.reconciliation_attempts < v_attempts)
        ORDER BY i.available_at, i.operation_id LIMIT p_limit FOR UPDATE SKIP LOCKED
    ) UPDATE crm.operation_intents i
        SET state = CASE WHEN p_state = 'pending' THEN 'submitting' ELSE 'uncertain' END,
            lease_token = pg_catalog.uuidv7(), fencing_token = i.fencing_token + 1,
            lease_incarnation = p_incarnation, lease_generation = p_generation,
            reconciliation_attempts = i.reconciliation_attempts + CASE WHEN p_state = 'uncertain' THEN 1 ELSE 0 END,
            lease_until = v_now + pg_catalog.make_interval(secs => p_ttl_seconds), updated_at = v_now
        FROM candidates c WHERE i.operation_id = c.operation_id
        RETURNING i.operation_id, i.subject_id, i.actor_id, i.input_digest, i.payload, i.state,
            i.lease_token, i.fencing_token, i.lease_until,
            i.origin_incarnation <> p_incarnation OR i.origin_generation <> p_generation, i.reconciliation_attempts;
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
    v_attempts integer := COALESCE(NULLIF(current_setting('flexcrm.crm_reconciliation_limit', true), '')::integer, 10);
    v_count integer;
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_worker');
    IF v_attempts < 1 OR p_kind IS NULL OR p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 100 THEN
        RAISE EXCEPTION 'invalid_operation_intent_recover' USING ERRCODE = '22023';
    END IF;
    WITH due AS (
        SELECT i.operation_id FROM crm.operation_intents i
        WHERE i.account_id = p_account_id AND i.company_id = p_company_id AND i.kind = p_kind
          AND i.parked_at IS NULL AND (
            (i.state = 'pending' AND i.available_at <= v_now
             AND (i.origin_incarnation <> p_incarnation OR i.origin_generation <> p_generation))
            OR (i.state IN ('submitting','uncertain') AND i.lease_token IS NOT NULL
                AND (i.lease_until <= v_now OR i.lease_incarnation <> p_incarnation OR i.lease_generation <> p_generation))
            OR (i.state = 'uncertain' AND i.lease_token IS NULL AND i.reconciliation_attempts >= v_attempts)
          )
        ORDER BY i.available_at, i.operation_id LIMIT p_limit FOR UPDATE SKIP LOCKED
    ) UPDATE crm.operation_intents i
        SET state = 'uncertain', available_at = v_now, updated_at = v_now,
            lease_token = NULL, lease_until = NULL, lease_incarnation = NULL, lease_generation = NULL,
            parked_at = CASE WHEN i.reconciliation_attempts >= v_attempts THEN v_now END,
            error_code = CASE WHEN i.reconciliation_attempts >= v_attempts THEN 'operation.manual_review'
                WHEN i.origin_incarnation <> p_incarnation OR i.origin_generation <> p_generation
                THEN 'operation.binding_changed' ELSE 'operation.lease_expired' END
        FROM due d WHERE i.operation_id = d.operation_id;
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
    v_attempts integer := COALESCE(NULLIF(current_setting('flexcrm.crm_reconciliation_limit', true), '')::integer, 10);
    v_issued integer;
    v_park boolean;
    v_now timestamptz;
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_worker');
    IF v_attempts < 1 OR p_expected_state IS NULL OR p_expected_state NOT IN ('submitting', 'uncertain')
        OR p_state IS NULL OR p_state NOT IN ('uncertain', 'succeeded', 'failed', 'cancelled')
        OR (p_state = 'uncertain' AND (p_retry_delay_seconds IS NULL OR p_retry_delay_seconds NOT BETWEEN 1 AND 86400))
        OR (p_state <> 'uncertain' AND p_retry_delay_seconds IS NOT NULL) THEN
        RAISE EXCEPTION 'invalid_operation_intent_outcome' USING ERRCODE = '22023';
    END IF;
    SELECT i.lease_until, i.reconciliation_attempts INTO v_lease_until, v_issued FROM crm.operation_intents i
    WHERE i.account_id = p_account_id AND i.company_id = p_company_id AND i.kind = p_kind
      AND i.operation_id = p_operation_id AND i.state = p_expected_state
      AND i.lease_token = p_lease_token AND i.fencing_token = p_fence
      AND i.lease_incarnation = p_incarnation AND i.lease_generation = p_generation
    FOR UPDATE NOWAIT;
    v_now := pg_catalog.clock_timestamp();
    IF v_lease_until IS NULL OR v_lease_until <= v_now THEN
        RETURN false;
    END IF;
    v_park := p_state = 'uncertain' AND (v_issued >= v_attempts OR p_error_code = 'operation.manual_review');
    UPDATE crm.operation_intents i
       SET state = p_state, lease_token = NULL, lease_until = NULL, updated_at = v_now,
           lease_incarnation = NULL, lease_generation = NULL,
           parked_at = CASE WHEN v_park THEN v_now END,
           result_ref = p_result_ref, receipt_digest = p_receipt_digest,
           error_code = CASE WHEN v_park THEN 'operation.manual_review' ELSE p_error_code END,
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
```

<a name="f2-2"></a>

## F2.2 · Связать проект и его рабочие области

[Карточка F2.2](../../phases/phase-02-collaboration/F2.2.md) · [Критерии](../../phases/phase-02-collaboration/F2.2.md#accept) · [Зависимости и контракты](../../specs/trace/F02.md#f2-2)

Владелец · Контур Projects

- `apps/messenger/database/migrations/2026_12_18_001022_bind_project_channel.php`
- `apps/feed/database/migrations/2026_12_18_001023_bind_project_feed_group.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

[Порядок CREATE INDEX CONCURRENTLY и VALIDATE](../db/production-order.sql) · [Приёмка под ролью Messenger](../db/verify-project-channel.sql) · [Попытка одновременной публикации и архива](../db/verify-project-feed-race.sh)

**`messenger.channel_scopes`** · [project-channel-expand.sql](../db/project-channel-expand.sql) · строки 1–8

```sql
-- F2.2 · 2026_12_18_001022_bind_project_channel.php, роль в транзакции messenger_migrator.
SET LOCAL ROLE messenger_owner;
ALTER TABLE messenger.channel_scopes
    ADD COLUMN project_id uuid,
    ADD CONSTRAINT channel_scopes_project_private CHECK (
        project_id IS NULL OR (company_id IS NOT NULL AND visibility_scope = 'company_private' AND channel_kind = 'team_private')
    ) NOT VALID;
RESET ROLE;
```

**`feed.project_group_scopes`** · [project-feed-scopes.sql](../db/project-feed-scopes.sql) · строки 1–182

```sql
-- F2.2 · 2026_12_18_001023_bind_project_feed_group.php, транзакция feed_migrator.
SET LOCAL ROLE feed_owner;
CREATE TABLE feed.project_group_scopes (
    company_id uuid NOT NULL,
    project_id uuid NOT NULL,
    group_id uuid NOT NULL CHECK (uuid_extract_version(group_id) IS NOT DISTINCT FROM 7),
    acl_epoch bigint NOT NULL CHECK (acl_epoch > 0),
    write_state text NOT NULL CHECK (write_state IN ('active','archived')),
    last_operation_id uuid,
    last_digest bytea CHECK (octet_length(last_digest)=32),
    CHECK ((last_operation_id IS NULL) = (last_digest IS NULL)),
    PRIMARY KEY (company_id,project_id),
    UNIQUE (company_id,group_id)
);
ALTER TABLE feed.project_group_scopes ENABLE ROW LEVEL SECURITY;
ALTER TABLE feed.project_group_scopes FORCE ROW LEVEL SECURITY;
REVOKE ALL ON feed.project_group_scopes FROM PUBLIC, feed_runtime, feed_worker;
GRANT SELECT ON feed.project_group_scopes TO feed_runtime, feed_worker;
DO $policies$
DECLARE
    visible_scope text := $scope$
        (SELECT NULLIF(current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
        AND company_id=ANY((SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),''),
            '{}')::uuid[])::uuid[])
    $scope$;
    scope text := visible_scope || $active$
        AND (SELECT current_setting('flexcrm.company_mode',true)) = 'scoped'
        AND company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
    $active$;
BEGIN
    EXECUTE format('CREATE POLICY local_select ON feed.project_group_scopes FOR SELECT TO feed_runtime,feed_worker USING (%s)',scope);
    -- Триггер распознаёт NEW.company_id в видимости даже при пустой или другой активной компании.
    EXECUTE format('CREATE POLICY project_group_owner_select ON feed.project_group_scopes FOR SELECT TO feed_owner USING (%s)',visible_scope);
    EXECUTE format('CREATE POLICY project_group_scope_insert ON feed.project_group_scopes FOR INSERT TO feed_owner WITH CHECK (%s)',scope);
    EXECUTE format('CREATE POLICY project_group_scope_update ON feed.project_group_scopes FOR UPDATE TO feed_owner USING (%s) WITH CHECK (%s)',scope,scope);
END
$policies$;

CREATE FUNCTION feed.assert_project_group_scope_v1(p_company uuid) RETURNS uuid
LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog,feed,pg_temp
AS $scope$
DECLARE
    aid uuid := NULLIF(current_setting('flexcrm.account_id',true),'')::uuid;
    cid uuid := NULLIF(current_setting('flexcrm.company_id',true),'')::uuid;
    visible uuid[] := COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),'')::uuid[],ARRAY[]::uuid[]);
BEGIN
    IF SESSION_USER NOT IN ('feed_runtime','feed_worker') OR aid IS NULL
        OR p_company IS NULL OR p_company IS DISTINCT FROM cid OR (cid=ANY(visible)) IS DISTINCT FROM true
        OR current_setting('flexcrm.company_mode',true) IS DISTINCT FROM 'scoped'
        OR NULLIF(current_setting('flexcrm.actor_id',true),'')::uuid IS NULL
        OR NULLIF(current_setting('flexcrm.active_role_id',true),'')::uuid IS NULL
        OR NOT EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol='tenant.binding/1'
            AND b.owner_id='tenant-postgres' AND b.resource_ref='account:'||aid::text
            AND b.incarnation=current_setting('feed.project_binding_incarnation',true)
            AND b.recovery_generation=current_setting('feed.project_binding_generation',true)) THEN
        RAISE EXCEPTION 'project_feed_scope_mismatch' USING ERRCODE='42501';
    END IF;
    RETURN aid;
END
$scope$;
REVOKE ALL ON FUNCTION feed.assert_project_group_scope_v1(uuid) FROM PUBLIC;

-- Вызывается до создания пакетной группы на том же pgsql по проверенному CRM Wire.
CREATE FUNCTION feed.lock_project_group_ensure_v1(p_company uuid,p_project uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog,feed,pg_temp
AS $ensure_lock$
DECLARE aid uuid := feed.assert_project_group_scope_v1(p_company);
BEGIN
    IF SESSION_USER <> 'feed_runtime' OR p_project IS NULL THEN
        RAISE EXCEPTION 'project_feed_ensure_scope_mismatch' USING ERRCODE='42501';
    END IF;
    IF NOT pg_try_advisory_xact_lock(hashtextextended(
        'feed.project_group.ensure:'||aid::text||':'||p_company::text||':'||p_project::text,6123)) THEN
        RAISE EXCEPTION 'project_feed_ensure_busy' USING ERRCODE='55P03';
    END IF;
END
$ensure_lock$;

CREATE FUNCTION feed.ensure_project_group_scope_v1(p_company uuid,p_project uuid,p_group uuid,p_epoch bigint)
RETURNS feed.project_group_scopes
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog,feed,pg_temp
AS $ensure$
DECLARE result feed.project_group_scopes%ROWTYPE;
BEGIN
    PERFORM feed.lock_project_group_ensure_v1(p_company,p_project);
    SELECT * INTO result FROM feed.project_group_scopes s
    WHERE s.company_id=p_company AND s.project_id=p_project FOR SHARE NOWAIT;
    IF FOUND THEN
        IF result.group_id IS DISTINCT FROM p_group THEN
            RAISE EXCEPTION 'project_feed_group_mismatch' USING ERRCODE='23514';
        END IF;
        RETURN result;
    END IF;
    INSERT INTO feed.project_group_scopes (company_id,project_id,group_id,acl_epoch,write_state)
    VALUES (p_company,p_project,p_group,p_epoch,'active') RETURNING * INTO result;
    RETURN result;
END
$ensure$;

-- Для подписанного CRM fence: точная привязка, монотонная эпоха, повтор того же перехода.
CREATE FUNCTION feed.apply_project_group_fence_v1(
    p_company uuid,p_project uuid,p_group uuid,p_epoch bigint,p_state text,p_operation uuid,p_digest bytea
)
RETURNS feed.project_group_scopes
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog,feed,pg_temp
AS $fence$
DECLARE result feed.project_group_scopes%ROWTYPE;
BEGIN
    PERFORM feed.assert_project_group_scope_v1(p_company);
    IF SESSION_USER <> 'feed_runtime' OR p_epoch IS NULL OR p_epoch <= 0
        OR p_state IS NULL OR p_state NOT IN ('active','archived') OR p_operation IS NULL
        OR octet_length(p_digest) IS DISTINCT FROM 32 THEN
        RAISE EXCEPTION 'project_feed_fence_scope_mismatch' USING ERRCODE='42501';
    END IF;
    SELECT * INTO result FROM feed.project_group_scopes s WHERE s.company_id=p_company
        AND s.project_id=p_project AND s.group_id=p_group FOR NO KEY UPDATE NOWAIT;
    IF NOT FOUND OR p_epoch < result.acl_epoch
        OR (p_epoch=result.acl_epoch AND (p_state IS DISTINCT FROM result.write_state
            OR p_operation IS DISTINCT FROM result.last_operation_id OR p_digest IS DISTINCT FROM result.last_digest))
        OR (p_epoch>result.acl_epoch AND p_operation IS NOT DISTINCT FROM result.last_operation_id)
        OR (result.write_state='archived' AND p_state='active') THEN
        RAISE EXCEPTION 'project_feed_fence_conflict' USING ERRCODE='23514';
    END IF;
    IF p_epoch > result.acl_epoch THEN
        UPDATE feed.project_group_scopes s SET acl_epoch=p_epoch,write_state=p_state,
            last_operation_id=p_operation,last_digest=p_digest
        WHERE s.company_id=p_company AND s.project_id=p_project RETURNING * INTO result;
    END IF;
    RETURN result;
END
$fence$;

-- Вызывается из SocKit MutationAuthorityFence::recheck и повторно из host commit.
CREATE FUNCTION feed.lock_project_group_write_v1(p_company uuid,p_project uuid,p_group uuid,p_epoch bigint)
RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog,feed,pg_temp
AS $writer$
BEGIN
    PERFORM feed.assert_project_group_scope_v1(p_company);
    IF NOT EXISTS (SELECT FROM feed.project_group_scopes s
        WHERE s.company_id=p_company AND s.project_id=p_project AND s.group_id=p_group
          AND s.acl_epoch=p_epoch AND s.write_state='active' FOR SHARE NOWAIT) THEN
        RAISE EXCEPTION 'project_feed_write_denied' USING ERRCODE='42501';
    END IF;
END
$writer$;

-- Обычная группа без привязки сохраняет свой путь. Известная проектная группа
-- проверяется и при вставке через старый security_invoker view.
CREATE FUNCTION feed.guard_project_group_host_post_v1() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,feed,pg_temp
AS $host$
DECLARE
    project uuid := NULLIF(current_setting('feed.project_write_project_id',true),'')::uuid;
    binding_project uuid;
BEGIN
    IF NEW.company_id IS NULL OR (NEW.company_id=ANY(COALESCE(NULLIF(
        current_setting('flexcrm.visible_company_ids',true),'')::uuid[],ARRAY[]::uuid[]))) IS DISTINCT FROM true THEN
        RAISE EXCEPTION 'feed_group_company_not_visible' USING ERRCODE='42501';
    END IF;
    SELECT s.project_id INTO binding_project FROM feed.project_group_scopes s
    WHERE s.company_id=NEW.company_id AND s.group_id=NEW.group_id;
    IF binding_project IS NOT NULL OR project IS NOT NULL THEN
        PERFORM feed.lock_project_group_write_v1(NEW.company_id,project,NEW.group_id,
            NULLIF(current_setting('feed.project_write_epoch',true),'')::bigint);
    END IF;
    RETURN NEW;
END
$host$;
CREATE TRIGGER project_group_post_insert BEFORE INSERT ON feed.post_meta
    FOR EACH ROW WHEN (NEW.surface_kind='group.feed') EXECUTE FUNCTION feed.guard_project_group_host_post_v1();

REVOKE ALL ON FUNCTION feed.lock_project_group_ensure_v1(uuid,uuid),
    feed.ensure_project_group_scope_v1(uuid,uuid,uuid,bigint),
    feed.apply_project_group_fence_v1(uuid,uuid,uuid,bigint,text,uuid,bytea),
    feed.lock_project_group_write_v1(uuid,uuid,uuid,bigint),
    feed.guard_project_group_host_post_v1() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION feed.lock_project_group_ensure_v1(uuid,uuid),
    feed.ensure_project_group_scope_v1(uuid,uuid,uuid,bigint),
    feed.apply_project_group_fence_v1(uuid,uuid,uuid,bigint,text,uuid,bytea) TO feed_runtime;
GRANT EXECUTE ON FUNCTION feed.lock_project_group_write_v1(uuid,uuid,uuid,bigint) TO feed_runtime,feed_worker;
RESET ROLE;
```

<a name="f2-3"></a>

## F2.3 · Создать поручение из конкретного сообщения

[Карточка F2.3](../../phases/phase-02-collaboration/F2.3.md) · [Критерии](../../phases/phase-02-collaboration/F2.3.md#accept) · [Зависимости и контракты](../../specs/trace/F02.md#f2-3)

Владелец · Контур Tasks

- `apps/crm/database/migrations/2026_12_18_001023_expand_task_origins.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`tasks.task_origins`** · [expand.sql](../db/expand.sql) · строки 31–49

```sql
CREATE TABLE tasks.task_origins (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    task_id uuid NOT NULL,
    kind text NOT NULL CHECK (kind IN ('message', 'shape')),
    source_space text NOT NULL,
    container_id uuid NOT NULL,
    item_id uuid NOT NULL,
    creator_id uuid NOT NULL,
    operation_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, task_id),
    UNIQUE (company_id, operation_id),
    FOREIGN KEY (company_id, task_id) REFERENCES tasks.tasks(company_id, id),
    CHECK ((kind = 'message' AND source_space IN ('messenger', 'entity_discussions'))
        OR (kind = 'shape' AND source_space = 'canvas'))
);
CREATE INDEX task_origins_source_idx ON tasks.task_origins (company_id, source_space, container_id, item_id);
```

<a name="f2-4"></a>

## F2.4 · Довести задачу до принятого результата

[Карточка F2.4](../../phases/phase-02-collaboration/F2.4.md) · [Критерии](../../phases/phase-02-collaboration/F2.4.md#accept) · [Зависимости и контракты](../../specs/trace/F02.md#f2-4)

Владелец · Контур Tasks

- `apps/crm/database/migrations/2026_12_18_001024_expand_result_attempts.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`tasks.result_attempts`** · [expand.sql](../db/expand.sql) · строки 51–85

```sql
CREATE TABLE tasks.result_attempts (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    task_id uuid NOT NULL,
    attempt_no integer NOT NULL CHECK (attempt_no > 0),
    submitted_by uuid NOT NULL,
    submitted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    result_text text,
    result_url text,
    decision text NOT NULL DEFAULT 'pending' CHECK (decision IN ('pending', 'returned', 'accepted', 'cancelled')),
    reviewer_id uuid,
    decided_at timestamptz,
    reason text,
    operation_id uuid NOT NULL,
    decision_operation_id uuid,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, task_id, attempt_no),
    UNIQUE (company_id, operation_id),
    UNIQUE (company_id, decision_operation_id),
    FOREIGN KEY (company_id, task_id) REFERENCES tasks.tasks(company_id, id),
    CHECK ((decision = 'pending') = (reviewer_id IS NULL AND decided_at IS NULL AND decision_operation_id IS NULL)),
    CHECK (decision = 'pending' OR (reviewer_id IS NOT NULL AND decided_at IS NOT NULL AND decided_at >= submitted_at AND decision_operation_id IS NOT NULL)),
    CHECK (decision <> 'returned' OR (reason IS NOT NULL AND length(btrim(reason)) > 0)),
    CHECK (reason IS NULL OR octet_length(reason) <= 4096),
    CHECK (result_text IS NULL OR (octet_length(result_text) <= 16384 AND result_text ~ '[^[:space:]]')),
    CHECK (result_url IS NULL OR (octet_length(result_url) <= 2048 AND position(chr(92) IN result_url) = 0
        AND result_url ~ '^https://([A-Za-z0-9][A-Za-z0-9.-]*|\[[0-9A-Fa-f:.]+\])(:[0-9]{1,5})?([/?#][^[:space:][:cntrl:]]*)?$')),
    -- F2.4: локальный CHECK до разрешения ссылок F3.4.
    CONSTRAINT result_attempts_inline_xor CHECK (num_nonnulls(result_text, result_url) = 1)
);
CREATE UNIQUE INDEX result_attempts_one_pending ON tasks.result_attempts (company_id, task_id) WHERE decision = 'pending';
CREATE INDEX result_attempts_history_idx ON tasks.result_attempts (company_id, task_id, attempt_no DESC, id DESC);
```

<a name="f3-1"></a>

## F3.1 · Пересобрать Диск на Vaulter

[Карточка F3.1](../../phases/phase-03-office/F3.1.md) · [Критерии](../../phases/phase-03-office/F3.1.md#accept) · [Зависимости и контракты](../../specs/trace/F03.md#f3-1)

Владелец · Контур DocumentVault

- `apps/files/database/migrations/2026_12_18_001031_expand_recent_nodes.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`files.recent_nodes`** · [expand.sql](../db/expand.sql) · строки 406–417

```sql
CREATE TABLE files.recent_nodes (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    actor_id uuid NOT NULL,
    node_id uuid NOT NULL,
    opened_at timestamptz NOT NULL CHECK (isfinite(opened_at)),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, actor_id, node_id)
);
CREATE INDEX recent_nodes_actor_idx ON files.recent_nodes (company_id, actor_id, opened_at DESC, id DESC);
CREATE INDEX recent_nodes_node_idx ON files.recent_nodes (company_id, node_id);
```

<a name="f3-4"></a>

## F3.4 · Прикрепить файл к задаче и сообщению

[Карточка F3.4](../../phases/phase-03-office/F3.4.md) · [Критерии](../../phases/phase-03-office/F3.4.md#accept) · [Зависимости и контракты](../../specs/trace/F03.md#f3-4)

Владелец · Контур Messenger

- `apps/crm/database/migrations/2026_12_18_001034_expand_result_files.php`
- `apps/messenger/database/migrations/2026_12_18_001035_expand_entity_attachment_intents.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

Расширение CHECK из [F2.4](#f2-4) входит в блок result_files. Сначала проверить читателя, затем включить запись файлового результата.

**`tasks.result_files`** · [expand.sql](../db/expand.sql) · строки 88–136

```sql
CREATE TABLE tasks.result_files (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    attempt_id uuid NOT NULL,
    node_id uuid NOT NULL,
    revision_kind text NOT NULL CHECK (revision_kind IN ('file', 'document')),
    revision_id uuid NOT NULL,
    ordinal integer NOT NULL CHECK (ordinal > 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, attempt_id, ordinal),
    UNIQUE (company_id, attempt_id, node_id, revision_kind, revision_id),
    FOREIGN KEY (company_id, attempt_id) REFERENCES tasks.result_attempts(company_id, id)
);
CREATE INDEX result_files_revision_idx ON tasks.result_files (company_id, node_id, revision_kind, revision_id);

ALTER TABLE tasks.result_attempts DROP CONSTRAINT result_attempts_inline_xor;
ALTER TABLE tasks.result_attempts ADD CONSTRAINT result_attempts_inline_max_one
    CHECK (num_nonnulls(result_text, result_url) <= 1);

CREATE FUNCTION tasks.check_result_attempt_content_v1() RETURNS trigger
LANGUAGE plpgsql SECURITY INVOKER
SET search_path = pg_catalog, tasks, pg_temp
AS $content$
DECLARE
    v_company uuid := NEW.company_id;
    v_attempt uuid;
    v_alternatives integer;
BEGIN
    IF TG_TABLE_NAME = 'result_attempts' THEN v_attempt := NEW.id;
    ELSE v_attempt := NEW.attempt_id;
    END IF;
    SELECT num_nonnulls(a.result_text, a.result_url)::integer + (EXISTS (
        SELECT FROM tasks.result_files f WHERE f.company_id = v_company AND f.attempt_id = v_attempt
    ))::integer INTO v_alternatives
    FROM tasks.result_attempts a WHERE a.company_id = v_company AND a.id = v_attempt;
    IF v_alternatives IS DISTINCT FROM 1 THEN
        RAISE EXCEPTION 'Допустим ровно один результат: текст, HTTPS-ссылка или пакет ревизий' USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END
$content$;
REVOKE ALL ON FUNCTION tasks.check_result_attempt_content_v1() FROM PUBLIC;
CREATE CONSTRAINT TRIGGER result_attempts_content_check
    AFTER INSERT OR UPDATE ON tasks.result_attempts DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION tasks.check_result_attempt_content_v1();
CREATE CONSTRAINT TRIGGER result_files_content_check
    AFTER INSERT ON tasks.result_files DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION tasks.check_result_attempt_content_v1();
```

**`messenger.attachment_intents`** · [expand.sql](../db/expand.sql) · строки 449–467

```sql
ALTER TABLE messenger.attachment_intents
    ALTER COLUMN channel_id DROP NOT NULL,
    ADD COLUMN entity_channel_id uuid,
    ADD COLUMN node_id uuid,
    ADD COLUMN link_mode text,
    ADD COLUMN revision_kind text,
    ADD COLUMN revision_id uuid,
    ADD CONSTRAINT attachment_intents_channel_xor CHECK (num_nonnulls(channel_id, entity_channel_id) = 1),
    ADD CONSTRAINT attachment_intents_entity_channel_fk FOREIGN KEY (company_id, entity_channel_id)
        REFERENCES messenger.entity_channels(company_id, chatom_channel_id),
    ADD CONSTRAINT attachment_intents_reference_shape CHECK (
        (entity_channel_id IS NULL AND num_nonnulls(node_id, link_mode, revision_kind, revision_id) = 0)
        OR (entity_channel_id IS NOT NULL AND company_id IS NOT NULL AND node_id IS NOT NULL
            AND ((link_mode IS NOT DISTINCT FROM 'live' AND revision_kind IS NULL AND revision_id IS NULL)
                OR (link_mode IS NOT DISTINCT FROM 'pin' AND revision_kind IS NOT NULL
                    AND revision_kind IN ('file','document') AND revision_id IS NOT NULL)))
    );
CREATE INDEX attachment_intents_entity_message_idx ON messenger.attachment_intents
    (company_id, entity_channel_id, message_id) WHERE entity_channel_id IS NOT NULL;
```

<a name="f3-6"></a>

## F3.6 · Объяснить каналы и режим тишины

[Карточка F3.6](../../phases/phase-03-office/F3.6.md) · [Критерии](../../phases/phase-03-office/F3.6.md#accept) · [Зависимости и контракты](../../specs/trace/F03.md#f3-6)

Владелец · Контур Notifications

- `apps/messenger/database/migrations/2026_12_18_001036_expand_notification_channels.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`notifications.preferences`** · [expand.sql](../db/expand.sql) · строки 469–471

```sql
ALTER TABLE notifications.preferences ADD COLUMN channel_modes jsonb NOT NULL DEFAULT '{}'::jsonb
    CHECK (jsonb_typeof(channel_modes) = 'object');
GRANT UPDATE (channel_modes) ON notifications.preferences TO messenger_runtime;
```

<a name="f4-2"></a>

## F4.2 · Назначить встречу и личное напоминание

[Карточка F4.2](../../phases/phase-04-calendar/F4.2.md) · [Критерии](../../phases/phase-04-calendar/F4.2.md#accept) · [Зависимости и контракты](../../specs/trace/F04.md#f4-2)

Владелец · Контур Calendar

- `apps/crm/database/migrations/2026_12_18_001042_expand_personal_reminders.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

[Планировщик сигналов](../db/personal-reminder-worker.sql)

**`calendar.events`** · [expand.sql](../db/expand.sql) · строки 138–138

```sql
ALTER TABLE calendar.events ADD COLUMN all_day_days smallint CHECK (all_day_days BETWEEN 1 AND 366);
```

**`calendar.personal_reminders`** · [expand.sql](../db/expand.sql) · строки 140–170

```sql
CREATE TABLE calendar.personal_reminders (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    owner_id uuid NOT NULL,
    source_type text,
    source_id uuid,
    occurrence_key timestamptz CHECK (isfinite(occurrence_key)),
    offset_minutes integer CHECK (offset_minutes BETWEEN 0 AND 43200),
    fire_at timestamptz NOT NULL CHECK (isfinite(fire_at)),
    tzid text NOT NULL CHECK (length(tzid) BETWEEN 1 AND 64),
    state text NOT NULL DEFAULT 'scheduled' CHECK (state IN ('scheduled', 'fired', 'cancelled')),
    fired_at timestamptz,
    cancelled_at timestamptz,
    wakeup_id uuid,
    operation_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK ((source_id IS NULL) = (source_type IS NULL)),
    CHECK (source_type IS NULL OR source_type IN ('task', 'event', 'deal')),
    CHECK (occurrence_key IS NULL OR source_type IS NOT DISTINCT FROM 'event'),
    CHECK (offset_minutes IS NULL OR source_id IS NOT NULL),
    CHECK ((state = 'fired') = (fired_at IS NOT NULL)),
    CHECK ((state = 'cancelled') = (cancelled_at IS NOT NULL)),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, operation_id)
);
CREATE INDEX personal_reminders_owner_idx ON calendar.personal_reminders (company_id, owner_id, fire_at, id);
CREATE INDEX personal_reminders_source_idx ON calendar.personal_reminders
    (company_id, owner_id, source_type, source_id, occurrence_key) WHERE state = 'scheduled' AND offset_minutes IS NOT NULL;
CREATE INDEX personal_reminders_schedule_idx ON calendar.personal_reminders (company_id, fire_at, id) WHERE state = 'scheduled';
```

<a name="f5-1"></a>

## F5.1 · Опубликовать сообщение и событие в ленте

[Карточка F5.1](../../phases/phase-05-views/F5.1.md) · [Критерии](../../phases/phase-05-views/F5.1.md#accept) · [Зависимости и контракты](../../specs/trace/F05.md#f5-1)

Владелец · Контур Feed

- `apps/feed/database/migrations/2026_12_18_001051_expand_post_subjects.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

[Выдача и подтверждение публикации](../db/feed-publication-worker.sql) · [Права записи и повторная проверка](../db/project-feed-host-write.sql) · [Делегированная квитанция](../db/standard-feed-host-write.sql) · [Ограниченные права Central](../db/feed-audience-reader-grants.sql) · [Создание поверхности отдела](../db/feed-department-provisioning.sql) · [Приёмка создания](../db/verify-department-surface-provision.sql) · [Операция в холдинге](../db/verify-holding-feed-scope.sql) · [Отдел и группа](../db/verify-feed-targets.sql) · [Синтетический прогон](../db/verify-standard-feed-worker.sql)

**`feed.publication_intents`** · [feed-publication-worker.sql](../db/feed-publication-worker.sql) · строки 1–279

```sql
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
```

**`feed.post_subjects`** · [expand.sql](../db/expand.sql) · строки 475–488

```sql
CREATE TABLE feed.post_subjects (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid,
    post_id uuid NOT NULL REFERENCES feed.post_meta(post_id),
    subject_company_id uuid NOT NULL,
    subject_type text NOT NULL CHECK (subject_type IN ('event', 'task', 'deal', 'file', 'document', 'canvas')),
    subject_id uuid NOT NULL,
    ordinal integer NOT NULL CHECK (ordinal > 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (post_id, ordinal),
    UNIQUE (post_id, subject_company_id, subject_type, subject_id),
    CHECK (company_id IS NULL OR company_id = subject_company_id)
);
CREATE INDEX post_subjects_subject_idx ON feed.post_subjects (subject_company_id, subject_type, subject_id, post_id);
```

<a name="f7-2"></a>

## F7.2 · Провести приход и внутреннее перемещение

[Карточка F7.2](../../phases/phase-07-commerce/F7.2.md) · [Критерии](../../phases/phase-07-commerce/F7.2.md#accept) · [Зависимости и контракты](../../specs/trace/F07.md#f7-2)

Владелец · Контур Commerce

- `apps/crm/database/migrations/2026_12_18_001072_expand_stock_documents.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`commerce.stock_documents`** · [expand.sql](../db/expand.sql) · строки 172–222

```sql
CREATE TABLE commerce.stock_documents (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    store_id uuid NOT NULL,
    source_location_id uuid NOT NULL,
    target_location_id uuid,
    number text NOT NULL CHECK (length(btrim(number)) BETWEEN 1 AND 64),
    kind text NOT NULL CHECK (kind IN ('receipt', 'transfer', 'count', 'writeoff', 'reversal')),
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'posting', 'in_transit', 'posted', 'reversed', 'uncertain', 'cancelled')),
    occurred_at timestamptz NOT NULL CHECK (isfinite(occurred_at)),
    source_ref text,
    reversed_document_id uuid,
    operation_id uuid NOT NULL,
    dispatch_operation_id uuid,
    receive_operation_id uuid,
    dispatch_state text CHECK (dispatch_state IN ('pending','confirmed','uncertain','failed')),
    receive_state text CHECK (receive_state IN ('pending','confirmed','uncertain','failed')),
    dispatched_at timestamptz,
    received_at timestamptz,
    reversal_reason text,
    posted_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, store_id, id),
    UNIQUE (company_id, store_id, number),
    UNIQUE (company_id, operation_id),
    UNIQUE (company_id, dispatch_operation_id),
    UNIQUE (company_id, receive_operation_id),
    FOREIGN KEY (company_id, store_id, reversed_document_id) REFERENCES commerce.stock_documents(company_id, store_id, id),
    CHECK ((kind = 'reversal') = (reversed_document_id IS NOT NULL)),
    CHECK (id IS DISTINCT FROM reversed_document_id),
    CHECK ((state IN ('posted', 'reversed')) = (posted_at IS NOT NULL)),
    CHECK (target_location_id IS NULL OR target_location_id <> source_location_id),
    CHECK ((kind = 'transfer' AND target_location_id IS NOT NULL) OR kind = 'reversal'
        OR (kind <> 'transfer' AND target_location_id IS NULL)),
    CHECK (kind = 'reversal' OR reversal_reason IS NULL),
    CHECK (kind <> 'reversal' OR COALESCE(char_length(btrim(reversal_reason)) BETWEEN 1 AND 2000, false)),
    CHECK ((dispatch_state IS NULL) = (dispatch_operation_id IS NULL)),
    CHECK ((receive_state IS NULL) = (receive_operation_id IS NULL)),
    CHECK (dispatch_operation_id IS NULL OR dispatch_operation_id IS DISTINCT FROM receive_operation_id),
    CHECK ((dispatched_at IS NOT NULL) = (dispatch_state IS NOT DISTINCT FROM 'confirmed')),
    CHECK ((received_at IS NOT NULL) = (receive_state IS NOT DISTINCT FROM 'confirmed')),
    CHECK (state <> 'in_transit' OR (kind = 'transfer' AND dispatched_at IS NOT NULL AND received_at IS NULL)),
    CHECK (receive_state IS NULL OR (kind = 'transfer' AND dispatched_at IS NOT NULL)),
    CHECK (kind <> 'transfer' OR state NOT IN ('posted','reversed') OR received_at IS NOT NULL)
);
CREATE UNIQUE INDEX stock_documents_one_active_reversal ON commerce.stock_documents (company_id, store_id, reversed_document_id)
    WHERE kind = 'reversal' AND state IN ('posting', 'in_transit', 'posted', 'uncertain');
CREATE INDEX stock_documents_journal_idx ON commerce.stock_documents (company_id, store_id, state, occurred_at DESC, id DESC);
```

**`commerce.stock_document_lines`** · [expand.sql](../db/expand.sql) · строки 224–253

```sql
CREATE TABLE commerce.stock_document_lines (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    document_id uuid NOT NULL,
    line_no integer NOT NULL CHECK (line_no > 0),
    item_id uuid NOT NULL,
    from_location_id uuid,
    to_location_id uuid,
    unit varchar(16) NOT NULL CHECK (length(btrim(unit)) > 0),
    quantity_units bigint NOT NULL CHECK (quantity_units >= 0),
    expected_on_hand bigint CHECK (expected_on_hand >= 0),
    transfer_id uuid,
    movement_id bigint CHECK (movement_id > 0),
    receipt_ref text,
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'intent', 'applied', 'uncertain', 'compensated', 'failed')),
    operation_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, document_id, line_no),
    UNIQUE (company_id, operation_id),
    FOREIGN KEY (company_id, document_id) REFERENCES commerce.stock_documents(company_id, id),
    CHECK (from_location_id IS NOT NULL OR to_location_id IS NOT NULL),
    CHECK (from_location_id IS DISTINCT FROM to_location_id),
    CHECK (quantity_units > 0 OR expected_on_hand IS NOT NULL),
    CHECK (num_nonnulls(transfer_id, movement_id) <= 1),
    CHECK (state NOT IN ('applied', 'compensated') OR receipt_ref IS NOT NULL)
);
CREATE INDEX stock_document_lines_item_idx ON commerce.stock_document_lines (company_id, item_id, document_id);
```

<a name="f7-3"></a>

## F7.3 · Зарезервировать, отгрузить и сверить остаток

[Карточка F7.3](../../phases/phase-07-commerce/F7.3.md) · [Критерии](../../phases/phase-07-commerce/F7.3.md#accept) · [Зависимости и контракты](../../specs/trace/F07.md#f7-3)

Владелец · Контур Commerce

- `apps/crm/database/migrations/2026_12_18_001073_read_commerce_order_return.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`crm.read_commerce_order_return_v1`** · [order-return.sql](../contracts/order-return.sql) · строки 6–87

```sql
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
```

<a name="f7-4"></a>

## F7.4 · Проверить состав сегмента и право контакта

[Карточка F7.4](../../phases/phase-07-commerce/F7.4.md) · [Критерии](../../phases/phase-07-commerce/F7.4.md#accept) · [Зависимости и контракты](../../specs/trace/F07.md#f7-4)

Владелец · Контур Sales

- `apps/crm/database/migrations/2026_12_18_001074_expand_segments.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`sales.segments`** · [expand.sql](../db/expand.sql) · строки 255–269

```sql
CREATE TABLE sales.segments (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    name text NOT NULL CHECK (length(btrim(name)) BETWEEN 1 AND 200),
    owner_id uuid NOT NULL,
    mode text NOT NULL CHECK (mode IN ('rules', 'static')),
    rules jsonb,
    rule_version integer NOT NULL DEFAULT 1 CHECK (rule_version > 0),
    archived_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id, rule_version),
    CHECK ((mode = 'rules') = (rules IS NOT NULL)),
    CHECK (rules IS NULL OR jsonb_typeof(rules) = 'object')
);
CREATE INDEX segments_owner_idx ON sales.segments (company_id, owner_id, created_at DESC, id DESC) WHERE archived_at IS NULL;
```

**`sales.segment_members`** · [expand.sql](../db/expand.sql) · строки 271–284

```sql
CREATE TABLE sales.segment_members (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    segment_id uuid NOT NULL,
    rule_version integer NOT NULL CHECK (rule_version > 0),
    recipient_id uuid NOT NULL,
    added_by uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, segment_id, rule_version, recipient_id),
    FOREIGN KEY (company_id, segment_id, rule_version) REFERENCES sales.segments(company_id, id, rule_version),
    FOREIGN KEY (company_id, recipient_id) REFERENCES sales.contacts(company_id, id)
);
CREATE INDEX segment_members_recipient_idx ON sales.segment_members (company_id, recipient_id, segment_id, rule_version);
```

**`sales.consent_evidence`** · [expand.sql](../db/expand.sql) · строки 286–307

```sql
CREATE TABLE sales.consent_evidence (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    recipient_id uuid NOT NULL,
    destination_key bytea NOT NULL CHECK (octet_length(destination_key) = 32),
    destination_key_version integer NOT NULL CHECK (destination_key_version > 0),
    list_id uuid NOT NULL,
    channel text NOT NULL CHECK (channel IN ('email', 'sms', 'messenger', 'voice')),
    purpose text NOT NULL CHECK (purpose ~ '^[a-z][a-z0-9_.-]{1,63}$'),
    policy_version text NOT NULL CHECK (length(policy_version) BETWEEN 1 AND 96),
    evidence_ref uuid NOT NULL,
    action text NOT NULL CHECK (action IN ('grant', 'revoke')),
    revision bigint NOT NULL CHECK (revision > 0),
    effective_at timestamptz NOT NULL,
    operation_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, operation_id),
    UNIQUE (company_id, recipient_id, list_id, channel, purpose, destination_key_version, destination_key, revision),
    FOREIGN KEY (company_id, recipient_id, list_id)
        REFERENCES sales.marketing_consents(company_id, recipient_id, list_id)
);
```

<a name="f7-5"></a>

## F7.5 · Подготовить кампанию и сверить отправку

[Карточка F7.5](../../phases/phase-07-commerce/F7.5.md) · [Критерии](../../phases/phase-07-commerce/F7.5.md#accept) · [Зависимости и контракты](../../specs/trace/F07.md#f7-5)

Владелец · Контур Sales

- `apps/crm/database/migrations/2026_12_18_001075_expand_campaigns.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`sales.campaigns`** · [expand.sql](../db/expand.sql) · строки 309–329

```sql
CREATE TABLE sales.campaigns (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    name text NOT NULL CHECK (length(btrim(name)) BETWEEN 1 AND 200),
    segment_id uuid NOT NULL,
    segment_version integer NOT NULL CHECK (segment_version > 0),
    owner_id uuid NOT NULL,
    list_id uuid NOT NULL,
    channel text NOT NULL CHECK (channel IN ('email', 'sms', 'messenger', 'voice')),
    purpose text NOT NULL CHECK (purpose ~ '^[a-z][a-z0-9_.-]{1,63}$'),
    template_revision_id uuid,
    scheduled_at timestamptz CHECK (isfinite(scheduled_at)),
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'ready', 'archived')),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    FOREIGN KEY (company_id, segment_id, segment_version) REFERENCES sales.segments(company_id, id, rule_version),
    CHECK (state <> 'ready' OR template_revision_id IS NOT NULL)
);
CREATE INDEX campaigns_owner_idx ON sales.campaigns (company_id, owner_id, state, updated_at DESC, id DESC);
```

**`sales.campaign_runs`** · [expand.sql](../db/expand.sql) · строки 331–352

```sql
CREATE TABLE sales.campaign_runs (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    campaign_id uuid NOT NULL,
    segment_id uuid NOT NULL,
    segment_version integer NOT NULL CHECK (segment_version > 0),
    snapshot jsonb NOT NULL CHECK (jsonb_typeof(snapshot) = 'object'),
    snapshot_digest bytea NOT NULL CHECK (octet_length(snapshot_digest) = 32),
    destination_key_version integer NOT NULL CHECK (destination_key_version > 0),
    scheduled_at timestamptz NOT NULL CHECK (isfinite(scheduled_at)),
    state text NOT NULL DEFAULT 'scheduled' CHECK (state IN ('scheduled', 'running', 'paused', 'finished', 'cancelled')),
    operation_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, operation_id),
    FOREIGN KEY (company_id, campaign_id) REFERENCES sales.campaigns(company_id, id),
    FOREIGN KEY (company_id, segment_id, segment_version) REFERENCES sales.segments(company_id, id, rule_version)
);
CREATE INDEX campaign_runs_schedule_idx ON sales.campaign_runs (company_id, scheduled_at, id) WHERE state IN ('scheduled', 'running');
CREATE INDEX campaign_runs_campaign_idx ON sales.campaign_runs (company_id, campaign_id, created_at DESC, id DESC);
```

**`sales.campaign_recipients`** · [expand.sql](../db/expand.sql) · строки 354–376

```sql
CREATE TABLE sales.campaign_recipients (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    run_id uuid NOT NULL,
    recipient_id uuid NOT NULL,
    destination_key bytea NOT NULL CHECK (octet_length(destination_key) = 32),
    current_delivery_id uuid,
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'excluded', 'accepted', 'confirmed', 'failed', 'uncertain')),
    reason text,
    checked_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, run_id, destination_key),
    UNIQUE (company_id, current_delivery_id),
    FOREIGN KEY (company_id, run_id) REFERENCES sales.campaign_runs(company_id, id),
    FOREIGN KEY (company_id, current_delivery_id) REFERENCES sales.marketing_delivery_intents(company_id, delivery_id),
    CHECK (state NOT IN ('accepted', 'confirmed', 'uncertain') OR (current_delivery_id IS NOT NULL AND checked_at IS NOT NULL)),
    CHECK (state <> 'excluded' OR (reason IS NOT NULL AND length(btrim(reason)) > 0)),
    CHECK (reason IS NULL OR reason ~ '^[a-z][a-z0-9_.-]{1,63}$')
);
CREATE INDEX campaign_recipients_progress_idx ON sales.campaign_recipients (company_id, run_id, state, id);
```

<a name="f7-7"></a>

## F7.7 · Связать кампанию с заявкой и продажей

[Карточка F7.7](../../phases/phase-07-commerce/F7.7.md) · [Критерии](../../phases/phase-07-commerce/F7.7.md#accept) · [Зависимости и контракты](../../specs/trace/F07.md#f7-7)

Владелец · Контур Sales

- `apps/crm/database/migrations/2026_12_18_001077_expand_campaign_attribution.php`
- `apps/crm/database/migrations/2026_12_18_001078_index_campaign_attribution.php`
- `apps/crm/database/migrations/2026_12_18_001079_validate_campaign_attribution.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

[Порядок для заполненной таблицы](../db/production-order.sql) заменяет построение индекса в транзакции лабораторного примера.

**`sales.requests`** · [expand.sql](../db/expand.sql) · строки 393–402

```sql
ALTER TABLE sales.requests
    ADD COLUMN campaign_recipient_id uuid,
    ADD COLUMN campaign_click_receipt_id uuid,
    ADD COLUMN campaign_attributed_at timestamptz,
    ADD CONSTRAINT requests_campaign_pair CHECK (num_nonnulls(campaign_recipient_id, campaign_click_receipt_id, campaign_attributed_at) IN (0, 3)) NOT VALID,
    ADD CONSTRAINT requests_campaign_recipient_fk FOREIGN KEY (company_id, campaign_recipient_id, campaign_click_receipt_id)
        REFERENCES sales.campaign_click_receipts(company_id, campaign_recipient_id, id) NOT VALID;
-- В реализации на заполненной таблице отдельный шаг CREATE INDEX CONCURRENTLY.
CREATE INDEX requests_campaign_recipient_idx ON sales.requests (company_id, campaign_recipient_id, id)
    WHERE campaign_recipient_id IS NOT NULL;
```

**`sales.campaign_click_receipts`** · [expand.sql](../db/expand.sql) · строки 379–391

```sql
CREATE TABLE sales.campaign_click_receipts (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    campaign_recipient_id uuid NOT NULL,
    simulator_event_id uuid NOT NULL,
    occurred_at timestamptz NOT NULL CHECK (isfinite(occurred_at)),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, simulator_event_id),
    UNIQUE (company_id, campaign_recipient_id, id),
    FOREIGN KEY (company_id, campaign_recipient_id) REFERENCES sales.campaign_recipients(company_id, id)
);
CREATE INDEX campaign_click_receipts_recipient_idx ON sales.campaign_click_receipts
    (company_id, campaign_recipient_id, occurred_at DESC, id DESC);
```

<a name="f8-1"></a>

## F8.1 · Собрать сайт из версионируемых блоков

[Карточка F8.1](../../phases/phase-08-sites/F8.1.md) · [Критерии](../../phases/phase-08-sites/F8.1.md#accept) · [Зависимости и контракты](../../specs/trace/F08.md#f8-1)

Владелец · Контур Sites

- `apps/crm/database/migrations/2026_12_18_001081_expand_sites.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`sites.sites`** · [expand.sql](../db/expand.sql) · строки 492–512

```sql
CREATE SCHEMA sites AUTHORIZATION crm_core_owner;
REVOKE ALL ON SCHEMA sites FROM PUBLIC;
GRANT USAGE ON SCHEMA sites TO crm_core_runtime, crm_core_worker;
SET LOCAL ROLE crm_core_owner;

CREATE TABLE sites.sites (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    hostname text COLLATE "C" NOT NULL CHECK (hostname ~ '^[a-z0-9][a-z0-9.-]{1,252}$'),
    domain_claim_id uuid,
    owner_id uuid NOT NULL,
    active_release_id uuid,
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'active', 'paused')),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, hostname),
    CHECK (state <> 'active' OR (active_release_id IS NOT NULL AND domain_claim_id IS NOT NULL))
);
CREATE INDEX sites_company_state_idx ON sites.sites (company_id, state, hostname);
```

**`sites.pages`** · [expand.sql](../db/expand.sql) · строки 514–528

```sql
CREATE TABLE sites.pages (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    site_id uuid NOT NULL,
    editor_id uuid NOT NULL,
    draft_no bigint CHECK (draft_no > 0),
    archived_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, site_id, id),
    FOREIGN KEY (company_id, site_id) REFERENCES sites.sites(company_id, id)
);
CREATE INDEX sites_pages_editor_idx ON sites.pages (company_id, site_id, updated_at DESC, id DESC) WHERE archived_at IS NULL;
```

**`sites.page_versions`** · [expand.sql](../db/expand.sql) · строки 530–547

```sql
CREATE TABLE sites.page_versions (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    site_id uuid NOT NULL,
    page_id uuid NOT NULL,
    revision_no bigint NOT NULL CHECK (revision_no > 0),
    title text NOT NULL CHECK (length(btrim(title)) BETWEEN 1 AND 200),
    blocks jsonb NOT NULL CHECK (jsonb_typeof(blocks) = 'array'),
    assets_ref uuid,
    digest bytea NOT NULL CHECK (octet_length(digest) = 32),
    schema_version integer NOT NULL CHECK (schema_version > 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, site_id, page_id, revision_no),
    FOREIGN KEY (company_id, site_id, page_id) REFERENCES sites.pages(company_id, site_id, id)
);
ALTER TABLE sites.pages ADD CONSTRAINT pages_draft_fk FOREIGN KEY (company_id, site_id, id, draft_no)
    REFERENCES sites.page_versions(company_id, site_id, page_id, revision_no);
```

<a name="f8-2"></a>

## F8.2 · Опубликовать форму и получить заявку

[Карточка F8.2](../../phases/phase-08-sites/F8.2.md) · [Критерии](../../phases/phase-08-sites/F8.2.md#accept) · [Зависимости и контракты](../../specs/trace/F08.md#f8-2)

Владелец · Контур Sites и Sales

- `apps/crm/database/migrations/2026_12_18_001083_expand_forms.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`sites.form_versions`** · [expand.sql](../db/expand.sql) · строки 585–599

```sql
CREATE TABLE sites.form_versions (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    site_id uuid NOT NULL,
    page_id uuid NOT NULL,
    revision_no bigint NOT NULL,
    block_key text NOT NULL CHECK (length(block_key) BETWEEN 1 AND 96),
    mapping jsonb NOT NULL CHECK (jsonb_typeof(mapping) = 'object'),
    consent_revision_id uuid,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, site_id, page_id, revision_no, id),
    UNIQUE (company_id, site_id, page_id, revision_no, block_key),
    FOREIGN KEY (company_id, site_id, page_id, revision_no) REFERENCES sites.page_versions(company_id, site_id, page_id, revision_no)
);
```

**`sites.submissions`** · [expand.sql](../db/expand.sql) · строки 601–626

```sql
CREATE TABLE sites.submissions (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    site_id uuid NOT NULL,
    release_id uuid NOT NULL,
    release_page_id uuid NOT NULL,
    page_id uuid NOT NULL,
    revision_no bigint NOT NULL,
    form_version_id uuid NOT NULL,
    operation_id uuid NOT NULL,
    payload_ref uuid,
    payload_digest bytea NOT NULL CHECK (octet_length(payload_digest) = 32),
    request_id uuid,
    state text NOT NULL DEFAULT 'accepted' CHECK (state IN ('accepted', 'linked', 'rejected', 'uncertain')),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, form_version_id, operation_id),
    FOREIGN KEY (company_id, site_id, release_id, release_page_id, page_id, revision_no)
        REFERENCES sites.release_pages(company_id, site_id, release_id, id, page_id, revision_no),
    FOREIGN KEY (company_id, site_id, page_id, revision_no, form_version_id)
        REFERENCES sites.form_versions(company_id, site_id, page_id, revision_no, id),
    CHECK ((state = 'linked') = (request_id IS NOT NULL))
);
CREATE INDEX submissions_reconcile_idx ON sites.submissions (company_id, state, created_at, id) WHERE state IN ('accepted', 'uncertain');
```

<a name="f8-3"></a>

## F8.3 · Связать витрину, корзину и доставку

[Карточка F8.3](../../phases/phase-08-sites/F8.3.md) · [Критерии](../../phases/phase-08-sites/F8.3.md#accept) · [Зависимости и контракты](../../specs/trace/F08.md#f8-3)

Владелец · Контур Sites и Commerce

- `apps/crm/database/migrations/2026_12_18_001084_expand_store_bindings.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`sites.store_bindings`** · [expand.sql](../db/expand.sql) · строки 628–646

```sql
CREATE TABLE sites.store_bindings (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    site_id uuid NOT NULL,
    release_id uuid NOT NULL,
    store_id uuid NOT NULL,
    price_channel_id uuid NOT NULL,
    fulfillment_ref text NOT NULL,
    configuration jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (
        jsonb_typeof(configuration) = 'object'
        AND (NOT (configuration ? 'deliveryMethods') OR jsonb_typeof(configuration->'deliveryMethods') = 'array')
        AND (NOT (configuration ? 'paymentRestrictions') OR jsonb_typeof(configuration->'paymentRestrictions') = 'object')
    ),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, site_id, release_id),
    FOREIGN KEY (company_id, site_id, release_id) REFERENCES sites.releases(company_id, site_id, id)
);
CREATE INDEX store_bindings_store_idx ON sites.store_bindings (company_id, store_id, site_id);
```

<a name="f8-5"></a>

## F8.5 · Выпустить страницы и вернуть предыдущую версию

[Карточка F8.5](../../phases/phase-08-sites/F8.5.md) · [Критерии](../../phases/phase-08-sites/F8.5.md#accept) · [Зависимости и контракты](../../specs/trace/F08.md#f8-5)

Владелец · Контур Sites

- `apps/crm/database/migrations/2026_12_18_001082_expand_releases.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`sites.releases`** · [expand.sql](../db/expand.sql) · строки 549–566

```sql
CREATE TABLE sites.releases (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    site_id uuid NOT NULL,
    release_no bigint NOT NULL CHECK (release_no > 0),
    manifest_digest bytea NOT NULL CHECK (octet_length(manifest_digest) = 32),
    author_id uuid NOT NULL,
    published_at timestamptz,
    operation_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, site_id, id),
    UNIQUE (company_id, site_id, release_no),
    UNIQUE (company_id, operation_id),
    FOREIGN KEY (company_id, site_id) REFERENCES sites.sites(company_id, id)
);
ALTER TABLE sites.sites ADD CONSTRAINT sites_active_release_fk FOREIGN KEY (company_id, id, active_release_id)
    REFERENCES sites.releases(company_id, site_id, id);
```

**`sites.release_pages`** · [expand.sql](../db/expand.sql) · строки 568–583

```sql
CREATE TABLE sites.release_pages (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    site_id uuid NOT NULL,
    release_id uuid NOT NULL,
    path text COLLATE "C" NOT NULL CHECK (length(path) BETWEEN 1 AND 1024 AND left(path, 1) = '/'),
    page_id uuid NOT NULL,
    revision_no bigint NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, site_id, release_id, id, page_id, revision_no),
    UNIQUE (company_id, site_id, release_id, path),
    FOREIGN KEY (company_id, site_id, release_id) REFERENCES sites.releases(company_id, site_id, id),
    FOREIGN KEY (company_id, site_id, page_id, revision_no) REFERENCES sites.page_versions(company_id, site_id, page_id, revision_no)
);
CREATE INDEX release_pages_version_idx ON sites.release_pages (company_id, site_id, page_id, revision_no);
```

<a name="f9-1"></a>

## F9.1 · Подготовить неизменяемый экземпляр и сейф

[Карточка F9.1](../../phases/phase-09-signing/F9.1.md) · [Критерии](../../phases/phase-09-signing/F9.1.md#accept) · [Зависимости и контракты](../../specs/trace/F09.md#f9-1)

Владелец · Контур DocumentTemplates

- `apps/crm/database/migrations/2026_12_18_001091_expand_signing_envelopes.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`workflows.signing_profiles`** · [expand.sql](../db/expand.sql) · строки 648–665

```sql
CREATE TABLE workflows.signing_profiles (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    legal_entity_ref uuid NOT NULL,
    provider text NOT NULL CHECK (provider ~ '^[a-z][a-z0-9_.-]{1,63}$'),
    provider_scope_key text NOT NULL CHECK (length(provider_scope_key) BETWEEN 1 AND 128),
    profile_version integer NOT NULL CHECK (profile_version > 0),
    config_ref uuid NOT NULL,
    valid_from timestamptz NOT NULL,
    retired_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, id, provider_scope_key),
    UNIQUE (company_id, legal_entity_ref, provider, profile_version),
    CHECK (retired_at IS NULL OR retired_at >= valid_from)
);
CREATE INDEX signing_profiles_active_idx ON workflows.signing_profiles (company_id, legal_entity_ref, provider, valid_from DESC, id DESC)
    WHERE retired_at IS NULL;
```

**`workflows.signing_envelopes`** · [expand.sql](../db/expand.sql) · строки 667–731

```sql
CREATE TABLE workflows.signing_envelopes (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    instance_id uuid NOT NULL,
    route_version integer NOT NULL CHECK (route_version > 0),
    legal_entity_ref uuid NOT NULL,
    subject_type text NOT NULL CHECK (subject_type IN ('personnel_case', 'contract')),
    subject_id uuid NOT NULL,
    node_id uuid NOT NULL,
    revision_kind text NOT NULL CHECK (revision_kind IN ('file', 'document')),
    revision_id uuid NOT NULL,
    digest bytea NOT NULL CHECK (octet_length(digest) = 32),
    supersedes_id uuid,
    registration_scope_id uuid,
    registration_series text,
    registration_year smallint,
    registration_no bigint,
    issued_at timestamptz,
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft','ready','pending','complete','refused','expired','cancelled')),
    operation_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, instance_id, id),
    UNIQUE (company_id, instance_id, subject_type, subject_id, id),
    UNIQUE (company_id, instance_id, subject_type, subject_id, legal_entity_ref, id),
    UNIQUE (company_id, supersedes_id),
    UNIQUE (company_id, operation_id),
    FOREIGN KEY (company_id, instance_id) REFERENCES workflows.instances(company_id, id),
    FOREIGN KEY (company_id, instance_id, subject_type, subject_id, legal_entity_ref, supersedes_id)
        REFERENCES workflows.signing_envelopes(company_id, instance_id, subject_type, subject_id, legal_entity_ref, id),
    CHECK (id IS DISTINCT FROM supersedes_id),
    CHECK (num_nonnulls(registration_scope_id, registration_series, registration_year, registration_no, issued_at) IN (0, 5)),
    CHECK (registration_series IS NULL OR registration_series ~ '^[A-Z0-9_-]{1,32}$'),
    CHECK (registration_year BETWEEN 1990 AND 2200),
    CHECK (registration_no > 0),
    CHECK (registration_scope_id IS NULL OR registration_scope_id = legal_entity_ref)
);
CREATE UNIQUE INDEX signing_envelopes_registration_idx
    ON workflows.signing_envelopes (company_id, registration_scope_id, registration_series, registration_year, registration_no)
    WHERE registration_no IS NOT NULL;
CREATE INDEX signing_envelopes_subject_idx ON workflows.signing_envelopes (company_id, subject_type, subject_id, created_at DESC, id DESC);
CREATE INDEX signing_envelopes_register_chrono_idx ON workflows.signing_envelopes (company_id, issued_at DESC, id DESC) WHERE issued_at IS NOT NULL;
CREATE INDEX signing_envelopes_register_idx ON workflows.signing_envelopes (company_id, state, issued_at DESC, id DESC) WHERE issued_at IS NOT NULL;

CREATE FUNCTION workflows.keep_signing_legal_entity_v1() RETURNS trigger
LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, workflows, pg_temp
AS $identity$
BEGIN
    IF OLD.legal_entity_ref IS DISTINCT FROM NEW.legal_entity_ref THEN
        RAISE EXCEPTION 'signing_legal_entity_is_immutable' USING ERRCODE='23514';
    END IF;
    IF OLD.issued_at IS NOT NULL AND
        (OLD.registration_scope_id,OLD.registration_series,OLD.registration_year,OLD.registration_no,OLD.issued_at)
            IS DISTINCT FROM
        (NEW.registration_scope_id,NEW.registration_series,NEW.registration_year,NEW.registration_no,NEW.issued_at) THEN
        RAISE EXCEPTION 'signing_registration_is_immutable' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END
$identity$;
REVOKE ALL ON FUNCTION workflows.keep_signing_legal_entity_v1() FROM PUBLIC;
CREATE TRIGGER signing_stable_legal_entity BEFORE UPDATE ON workflows.signing_envelopes
    FOR EACH ROW EXECUTE FUNCTION workflows.keep_signing_legal_entity_v1();
```

**`workflows.signing_parties`** · [expand.sql](../db/expand.sql) · строки 733–749

```sql
CREATE TABLE workflows.signing_parties (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    envelope_id uuid NOT NULL,
    ordinal integer NOT NULL CHECK (ordinal > 0),
    identity_ref uuid NOT NULL,
    authority_ref text NOT NULL CHECK (length(authority_ref) BETWEEN 1 AND 256),
    required boolean NOT NULL DEFAULT true,
    state text NOT NULL DEFAULT 'waiting' CHECK (state IN ('waiting','ready','confirmed','refused','expired')),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, envelope_id, ordinal, identity_ref),
    FOREIGN KEY (company_id, envelope_id) REFERENCES workflows.signing_envelopes(company_id, id)
);
CREATE INDEX signing_parties_inbox_idx ON workflows.signing_parties (company_id, identity_ref, state, id);
```

<a name="f9-2"></a>

## F9.2 · Провести договор через очередь сторон

[Карточка F9.2](../../phases/phase-09-signing/F9.2.md) · [Критерии](../../phases/phase-09-signing/F9.2.md#accept) · [Зависимости и контракты](../../specs/trace/F09.md#f9-2)

Владелец · Контур Workflows

- `apps/crm/database/migrations/2026_12_18_001092_expand_signing_attempts.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`workflows.signing_attempts`** · [expand.sql](../db/expand.sql) · строки 751–777

```sql
CREATE TABLE workflows.signing_attempts (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    party_id uuid NOT NULL,
    profile_id uuid NOT NULL,
    provider_scope_key text NOT NULL,
    provider_operation_ref text CHECK (length(provider_operation_ref) BETWEEN 1 AND 256),
    sent_at timestamptz,
    process_due_at timestamptz NOT NULL CHECK (isfinite(process_due_at)),
    provider_expires_at timestamptz NOT NULL CHECK (isfinite(provider_expires_at)),
    evidence_id uuid,
    state text NOT NULL DEFAULT 'intent' CHECK (state IN ('intent','sent','uncertain','verifying','confirmed','refused','expired','cancelled','conflict')),
    operation_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, operation_id),
    UNIQUE (company_id, provider_scope_key, provider_operation_ref),
    FOREIGN KEY (company_id, party_id) REFERENCES workflows.signing_parties(company_id, id),
    FOREIGN KEY (company_id, profile_id, provider_scope_key) REFERENCES workflows.signing_profiles(company_id, id, provider_scope_key),
    CHECK (state <> 'confirmed' OR evidence_id IS NOT NULL)
);
CREATE UNIQUE INDEX signing_attempts_one_open ON workflows.signing_attempts (company_id, party_id)
    WHERE state IN ('intent','sent','uncertain','verifying','conflict');
CREATE INDEX signing_attempts_reconcile_idx ON workflows.signing_attempts (company_id, state, provider_expires_at, id);
CREATE INDEX signing_attempts_party_idx ON workflows.signing_attempts (company_id, party_id, created_at DESC, id DESC);
```

<a name="f9-3"></a>

## F9.3 · Развести кадровую группу и экземпляр сотрудника

[Карточка F9.3](../../phases/phase-09-signing/F9.3.md) · [Критерии](../../phases/phase-09-signing/F9.3.md#accept) · [Зависимости и контракты](../../specs/trace/F09.md#f9-3)

Владелец · Контур Workflows

- `apps/crm/database/migrations/2026_12_18_001093_expand_personnel_batches.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`workflows.personnel_batches`** · [expand.sql](../db/expand.sql) · строки 779–797

```sql
CREATE TABLE workflows.personnel_batches (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    author_id uuid NOT NULL,
    org_ref uuid NOT NULL,
    template_revision_id uuid NOT NULL,
    initiated_by text NOT NULL CHECK (initiated_by IN ('company','employee')),
    snapshot_ref uuid NOT NULL,
    audience_digest bytea NOT NULL CHECK (octet_length(audience_digest) = 32),
    due_at timestamptz,
    operation_id uuid NOT NULL,
    stopped_at timestamptz,
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, operation_id)
);
CREATE INDEX personnel_batches_author_idx ON workflows.personnel_batches (company_id, author_id, created_at DESC, id DESC);
```

**`workflows.personnel_cases`** · [expand.sql](../db/expand.sql) · строки 799–825

```sql
CREATE TABLE workflows.personnel_cases (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    batch_id uuid,
    employee_id uuid NOT NULL,
    instance_id uuid,
    draft_ref uuid,
    subject_type text GENERATED ALWAYS AS ('personnel_case'::text) STORED,
    current_envelope_id uuid,
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft','prepared','approval','signing','complete','refused','cancelled')),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, batch_id, employee_id),
    UNIQUE (company_id, instance_id),
    FOREIGN KEY (company_id, batch_id) REFERENCES workflows.personnel_batches(company_id, id),
    FOREIGN KEY (company_id, instance_id) REFERENCES workflows.instances(company_id, id),
    FOREIGN KEY (company_id, instance_id, subject_type, id, current_envelope_id)
        REFERENCES workflows.signing_envelopes(company_id, instance_id, subject_type, subject_id, id),
    CHECK ((batch_id IS NULL) = (instance_id IS NULL)),
    CHECK (state <> 'draft' OR (batch_id IS NULL AND draft_ref IS NOT NULL)),
    CHECK (state IN ('draft','cancelled') OR (batch_id IS NOT NULL AND instance_id IS NOT NULL)),
    CHECK (instance_id IS NOT NULL OR current_envelope_id IS NULL),
    CHECK (state NOT IN ('signing','complete') OR current_envelope_id IS NOT NULL)
);
CREATE INDEX personnel_cases_employee_idx ON workflows.personnel_cases (company_id, employee_id, state, created_at DESC, id DESC);
```

<a name="f9-5"></a>

## F9.5 · Записать доказательство в Files и сверить поступление в CRM

[Карточка F9.5](../../phases/phase-09-signing/F9.5.md) · [Критерии](../../phases/phase-09-signing/F9.5.md#accept) · [Зависимости и контракты](../../specs/trace/F09.md#f9-5)

Владелец · Контур DocumentTemplates

- `apps/files/database/migrations/2026_12_18_001091_expand_signing_evidence.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`files.signing_evidence`** · [expand.sql](../db/expand.sql) · строки 419–444

```sql
CREATE TABLE files.signing_evidence (
    company_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT uuidv7(),
    envelope_id uuid NOT NULL,
    attempt_id uuid NOT NULL,
    party_id uuid NOT NULL,
    profile_id uuid NOT NULL,
    source_node_id uuid NOT NULL,
    source_revision_kind text NOT NULL CHECK (source_revision_kind IN ('file', 'document')),
    source_revision_id uuid NOT NULL,
    source_digest bytea NOT NULL CHECK (octet_length(source_digest) = 32),
    artifact_node_id uuid NOT NULL,
    artifact_revision_id uuid NOT NULL,
    artifact_digest bytea NOT NULL CHECK (octet_length(artifact_digest) = 32),
    received_at timestamptz NOT NULL,
    verdict text NOT NULL CHECK (verdict IN ('valid', 'invalid')),
    verification_policy text NOT NULL CHECK (length(verification_policy) BETWEEN 1 AND 96),
    receipt_id uuid NOT NULL,
    operation_id uuid NOT NULL,
    input_digest bytea NOT NULL CHECK (octet_length(input_digest) = 32),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (company_id, id),
    UNIQUE (company_id, attempt_id, receipt_id),
    UNIQUE (company_id, operation_id)
);
CREATE INDEX signing_evidence_envelope_idx ON files.signing_evidence (company_id, envelope_id, received_at DESC, id DESC);
```

<a name="f9-6"></a>

## F9.6 · Настроить реестр подписания, нумерацию и область видимости

[Карточка F9.6](../../phases/phase-09-signing/F9.6.md) · [Критерии](../../phases/phase-09-signing/F9.6.md#accept) · [Зависимости и контракты](../../specs/trace/F09.md#f9-6)

Владелец · Контур Workflows

- `apps/crm/database/migrations/2026_12_18_001096_create_signing_register_view.php`

[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)

**`workflows.signing_register`** · [expand.sql](../db/expand.sql) · строки 829–832

```sql
CREATE VIEW workflows.signing_register WITH (security_invoker = true) AS
SELECT company_id, id, subject_type, subject_id, state, registration_scope_id,
    registration_series, registration_year, registration_no, issued_at
FROM workflows.signing_envelopes WHERE issued_at IS NOT NULL;
```
