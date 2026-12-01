# S03.3 — Plane 2 DDL схем `org` и `access` (`AzGuard`, роли, 9-арг. `verify_epoch_fence_v1`, `acc_app_seat_assignments`)

> **Модульный срез спецификации:** [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

#### B. `org` и `access` (`wave_01` — оргструктура, `AzGuard`, единые места `acc_seat_pool_caps` + `acc_app_seat_assignments`, Anti-Lockout)

```sql
-- =============================================================================
-- WAVE 01: org, access (Owner: crm_core_owner)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS org    AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS access AUTHORIZATION crm_core_owner;

CREATE TABLE org.companies (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    parent_id       uuid        NULL REFERENCES org.companies(id) ON DELETE RESTRICT,
    company_path    ext.ltree   NOT NULL,
    is_root_company boolean     NOT NULL DEFAULT false,
    title           text        NOT NULL,
    inn             varchar(12) NULL,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_org_companies_path ON org.companies USING gist (company_path ext.gist_ltree_ops(siglen=64));
CREATE UNIQUE INDEX uq_org_single_root_company ON org.companies (account_id) WHERE is_root_company = true;

CREATE TABLE org.departments (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL REFERENCES org.companies(id) ON DELETE RESTRICT,
    parent_id       uuid        NULL REFERENCES org.departments(id) ON DELETE RESTRICT,
    dept_path       ext.ltree   NOT NULL,
    head_user_id    uuid        NULL,
    title           text        NOT NULL,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_org_departments_company_path
    ON org.departments USING gist (company_id, dept_path ext.gist_ltree_ops(siglen=128));

CREATE TABLE org.memberships (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL REFERENCES org.companies(id) ON DELETE RESTRICT,
    user_id         uuid        NOT NULL,
    primary_dept_id uuid        NULL REFERENCES org.departments(id) ON DELETE SET NULL,
    dept_path       ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended', 'deactivated')),
    seat_kind       text        NOT NULL DEFAULT 'internal_employee' CHECK (seat_kind IN ('internal_employee', 'external_collaborator')),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, user_id)
);
CREATE INDEX idx_org_memberships_company_user ON org.memberships (company_id, user_id, status);

-- Каноническая STABLE PARALLEL SAFE функция вычисления видимых компаний для InitPlan RLS
CREATE OR REPLACE FUNCTION org.resolve_visible_companies_v1()
RETURNS uuid[]
LANGUAGE sql
STABLE
PARALLEL SAFE
SET search_path = pg_catalog, org, pg_temp
AS $$
    SELECT CASE
        WHEN NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '') IS NOT NULL THEN
            string_to_array(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ',')::uuid[]
        WHEN NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '') IS NOT NULL THEN
            ARRAY[pg_catalog.current_setting('flexcrm.active_company_id', true)::uuid]
        ELSE ARRAY[]::uuid[]
    END;
$$;
REVOKE ALL ON FUNCTION org.resolve_visible_companies_v1() FROM PUBLIC;
GRANT USAGE ON SCHEMA org TO
    crm_core_runtime, crm_core_worker, crm_core_maintenance,
    office_files_runtime, office_files_worker,
    messenger_runtime, messenger_worker,
    feed_runtime, feed_worker,
    ai_gateway_runtime, ai_gateway_worker,
    org_tree_reader;
GRANT EXECUTE ON FUNCTION org.resolve_visible_companies_v1() TO
    crm_core_runtime, crm_core_worker, crm_core_maintenance,
    office_files_runtime, office_files_worker,
    messenger_runtime, messenger_worker,
    feed_runtime, feed_worker,
    ai_gateway_runtime, ai_gateway_worker,
    org_tree_reader;

-- Единый реестр квот пулов и пофамильных назначений мест в Plane 2 (CF-11, ADR-N20)
-- Упраздняет дубли org.mod_vertical_seat_assignments и mod.app_seat_assignments!
CREATE TABLE access.acc_seat_pool_caps (
    account_id         uuid        NOT NULL,
    slot_key           varchar(64) NOT NULL CHECK (slot_key ~ '^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$'),
    edition_code       text        NOT NULL,
    licensing_mode     varchar(32) NOT NULL CHECK (licensing_mode IN (
        'per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats', 'free', 'included_in_tariff'
    )),
    seat_dependency    varchar(32) NOT NULL CHECK (seat_dependency IN (
        'requires_base_seat', 'standalone_external_allowed', 'none'
    )),
    pool_state         varchar(32) NOT NULL DEFAULT 'active' CHECK (pool_state IN (
        'active', 'grace_over_quota', 'read_only_over_quota', 'suspended_unpaid'
    )),
    purchased_seats    integer     NOT NULL CHECK (purchased_seats >= 0),
    grace_excess_seats integer     NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
    assigned_seats     integer     NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
    policy_epoch       bigint      NOT NULL CHECK (policy_epoch >= 1),
    app_seat_epoch     bigint      NOT NULL CHECK (app_seat_epoch >= 1),
    grace_ends_at      timestamptz NULL,
    synced_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, slot_key),
    CONSTRAINT chk_tenant_pool_cap CHECK (assigned_seats <= purchased_seats + grace_excess_seats)
);

CREATE TABLE access.acc_app_seat_assignments (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    user_id           uuid        NOT NULL,
    slot_key          varchar(64) NOT NULL CHECK (slot_key ~ '^(plan|app):[a-z][a-z0-9_]{1,47}$'),
    cp_allocation_id  uuid        NOT NULL UNIQUE,
    seat_ordinal      integer     NOT NULL CHECK (seat_ordinal >= 1),
    is_pinned         boolean     NOT NULL DEFAULT false,
    assignment_state  varchar(32) NOT NULL DEFAULT 'active' CHECK (assignment_state IN (
        'active', 'blocked_over_quota', 'suspended_unpaid', 'revoked'
    )),
    app_seat_epoch    bigint      NOT NULL CHECK (app_seat_epoch >= 1),
    custody_proof     bytea       NOT NULL CHECK (octet_length(custody_proof) = 64),
    signing_kid       text        NOT NULL,
    assigned_by       uuid        NOT NULL,
    assigned_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    revoked_at        timestamptz NULL,
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    FOREIGN KEY (account_id, slot_key) REFERENCES access.acc_seat_pool_caps (account_id, slot_key) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX uq_acc_app_seat_active_user_slot
    ON access.acc_app_seat_assignments (account_id, slot_key, user_id)
    WHERE assignment_state IN ('active', 'blocked_over_quota');
CREATE INDEX idx_acc_app_seats_user_lookup
    ON access.acc_app_seat_assignments (account_id, user_id)
    INCLUDE (slot_key, assignment_state, seat_ordinal, custody_proof, signing_kid, app_seat_epoch);
CREATE INDEX idx_acc_app_seats_slot_priority
    ON access.acc_app_seat_assignments (account_id, slot_key, is_pinned DESC, seat_ordinal ASC)
    WHERE assignment_state = 'active';

CREATE TABLE access.acc_seat_mutation_outbox (
    id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id     uuid        NOT NULL,
    event_type     text        NOT NULL CHECK (event_type IN (
        'seat.custody.confirmed', 'seat.custody.released', 'seat.custody.transferred'
    )),
    app_seat_epoch bigint      NOT NULL CHECK (app_seat_epoch >= 1),
    payload        jsonb       COMPRESSION lz4 NOT NULL,
    created_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    dispatched_at  timestamptz NULL
);

-- Динамические роли, пресеты, назначения, единственная активная роль, Resource ACL и 4-мерный Epoch Fence
CREATE TABLE access.acc_roles (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    company_id        uuid        NULL,
    archetype         text        NULL CHECK (archetype IN (
        'account_owner', 'company_admin', 'department_head', 'employee', 'external_collaborator'
    )),
    slug              text        NOT NULL CHECK (slug ~ '^[a-z][a-z0-9_.-]{1,63}$'),
    title             text        NOT NULL,
    required_app_slot varchar(64) NULL CHECK (required_app_slot IS NULL OR required_app_slot ~ '^app:[a-z][a-z0-9_]{1,47}$'),
    is_system         boolean     NOT NULL DEFAULT false,
    version           bigint      NOT NULL DEFAULT 1,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE NULLS NOT DISTINCT (account_id, company_id, slug)
);

CREATE TABLE access.acc_role_permissions (
    id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id       uuid        NOT NULL,
    role_id          uuid        NOT NULL REFERENCES access.acc_roles(id) ON DELETE CASCADE,
    permission_key   text        NOT NULL CHECK (permission_key ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'
                                                 AND permission_key !~ '^ai\.'),
    data_scope       text        NOT NULL CHECK (data_scope IN (
        'none', 'own', 'coassignee', 'department', 'department_tree', 'company', 'holding_subtree', 'holding_all'
    )),
    stage_ids        uuid[]      NULL,
    fls_policy_json  jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    UNIQUE (role_id, permission_key)
);

CREATE TABLE access.acc_role_preset_lineage (
    role_id          uuid        NOT NULL REFERENCES access.acc_roles(id) ON DELETE CASCADE,
    preset_key       text        NOT NULL,
    last_synced_hash char(64)    NOT NULL,
    customized_keys  jsonb       NOT NULL DEFAULT '[]'::jsonb,
    updated_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (role_id, preset_key)
);

CREATE TABLE access.acc_user_role_assignments (
    id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id       uuid        NOT NULL,
    company_id       uuid        NOT NULL,
    user_id          uuid        NOT NULL,
    role_id          uuid        NOT NULL REFERENCES access.acc_roles(id) ON DELETE RESTRICT,
    scope_type       text        NOT NULL CHECK (scope_type IN ('account', 'company', 'department_subtree', 'project', 'pipeline', 'resource', 'own')),
    scope_ltree      ext.ltree   NULL,
    resource_type    text        NULL,
    resource_id      uuid        NULL,
    is_fallback      boolean     NOT NULL DEFAULT false,
    created_at       timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_acc_ura_user_company ON access.acc_user_role_assignments (company_id, user_id, role_id);

CREATE TABLE access.acc_active_role_sessions (
    account_id     uuid        NOT NULL,
    session_id     uuid        NOT NULL,
    company_id     uuid        NOT NULL,
    user_id        uuid        NOT NULL,
    active_role_id uuid        NOT NULL REFERENCES access.acc_roles(id) ON DELETE RESTRICT,
    role_epoch     bigint      NOT NULL DEFAULT 1 CHECK (role_epoch >= 1),
    switched_at    timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, session_id)
);
CREATE INDEX idx_acc_ars_user_company ON access.acc_active_role_sessions (account_id, company_id, user_id);

CREATE TABLE access.acc_epoch_fence (
    account_id     uuid        NOT NULL,
    user_id        uuid        NOT NULL, -- 00000000-0000-0000-0000-000000000000 для account-level policy_epoch
    rev_epoch      bigint      NOT NULL DEFAULT 1 CHECK (rev_epoch >= 1),
    policy_epoch   bigint      NOT NULL DEFAULT 1 CHECK (policy_epoch >= 1),
    role_epoch     bigint      NOT NULL DEFAULT 1 CHECK (role_epoch >= 1),
    app_seat_epoch bigint      NOT NULL DEFAULT 1 CHECK (app_seat_epoch >= 1),
    updated_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, user_id)
);

CREATE TABLE access.acc_resource_acls (
    id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id     uuid        NOT NULL,
    company_id     uuid        NOT NULL,
    entity_type    text        NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
    entity_id      uuid        NOT NULL,
    principal_urn  text        NOT NULL,
    allowed_actions text[]     NOT NULL,
    acl_version    bigint      NOT NULL DEFAULT 1,
    granted_by     uuid        NOT NULL,
    created_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, entity_type, entity_id, principal_urn)
);

CREATE TABLE access.acc_quota_counters (
    account_id     uuid        NOT NULL,
    quota_key      text        NOT NULL CHECK (quota_key ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.limit$'),
    current_value  bigint      NOT NULL DEFAULT 0 CHECK (current_value >= 0),
    updated_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, quota_key)
);

-- Канонический 9-аргументный Fail-Closed Epoch Fence (ADR-N16, точное равенство 4 эпох + session_id)
CREATE OR REPLACE FUNCTION access.verify_epoch_fence_v1(
    p_account_id uuid, p_session_id uuid, p_company_id uuid, p_actor_id uuid, p_active_role_id uuid,
    p_expected_rev_epoch bigint, p_expected_policy_epoch bigint,
    p_expected_role_epoch bigint, p_expected_app_seat_epoch bigint
) RETURNS TABLE (
    fence_ok boolean, stale_dimension varchar(32),
    actual_rev_epoch bigint, actual_policy_epoch bigint,
    actual_role_epoch bigint, actual_app_seat_epoch bigint
)
LANGUAGE plpgsql
STABLE
PARALLEL SAFE
SECURITY DEFINER
SET search_path = pg_catalog, access, pg_temp
AS $$
DECLARE
    v_acct_pol bigint;
    v_rev      bigint;
    v_rol      bigint;
    v_seat     bigint;
    v_cur_role uuid;
BEGIN
    SELECT f.policy_epoch INTO v_acct_pol
      FROM access.acc_epoch_fence f
     WHERE f.account_id = p_account_id
       AND f.user_id = '00000000-0000-0000-0000-000000000000'::uuid;

    SELECT f.rev_epoch, f.role_epoch, f.app_seat_epoch
      INTO v_rev, v_rol, v_seat
      FROM access.acc_epoch_fence f
     WHERE f.account_id = p_account_id AND f.user_id = p_actor_id;

    SELECT s.active_role_id INTO v_cur_role
      FROM access.acc_active_role_sessions s
     WHERE s.account_id = p_account_id AND s.session_id = p_session_id
       AND s.company_id = p_company_id AND s.user_id = p_actor_id;

    -- S11 Fail-Closed: отсутствие доказательства эпох никогда не подменяется 1!
    IF v_acct_pol IS NULL OR v_rev IS NULL OR v_rol IS NULL OR v_seat IS NULL THEN
        RETURN QUERY SELECT false, 'missing_epoch_fence'::varchar(32),
            COALESCE(v_rev, 0), COALESCE(v_acct_pol, 0), COALESCE(v_rol, 0), COALESCE(v_seat, 0);
        RETURN;
    END IF;

    actual_rev_epoch      := v_rev;
    actual_policy_epoch   := v_acct_pol;
    actual_role_epoch     := v_rol;
    actual_app_seat_epoch := v_seat;

    -- Точное совпадение в обе стороны (блокирует и устаревший токен, и опережающий токен на отстающей реплике)
    IF actual_rev_epoch <> p_expected_rev_epoch THEN
        RETURN QUERY SELECT false, 'rev_epoch'::varchar(32), actual_rev_epoch, actual_policy_epoch, actual_role_epoch, actual_app_seat_epoch;
    ELSIF actual_policy_epoch <> p_expected_policy_epoch THEN
        RETURN QUERY SELECT false, 'policy_epoch'::varchar(32), actual_rev_epoch, actual_policy_epoch, actual_role_epoch, actual_app_seat_epoch;
    ELSIF actual_role_epoch <> p_expected_role_epoch OR v_cur_role IS DISTINCT FROM p_active_role_id THEN
        RETURN QUERY SELECT false, 'role_epoch'::varchar(32), actual_rev_epoch, actual_policy_epoch, actual_role_epoch, actual_app_seat_epoch;
    ELSIF actual_app_seat_epoch <> p_expected_app_seat_epoch THEN
        RETURN QUERY SELECT false, 'app_seat_epoch'::varchar(32), actual_rev_epoch, actual_policy_epoch, actual_role_epoch, actual_app_seat_epoch;
    ELSE
        RETURN QUERY SELECT true, NULL::varchar(32), actual_rev_epoch, actual_policy_epoch, actual_role_epoch, actual_app_seat_epoch;
    END IF;
END;
$$;
REVOKE ALL ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) FROM PUBLIC;
GRANT USAGE ON SCHEMA access TO
    crm_core_runtime, crm_core_worker, crm_core_maintenance,
    office_files_runtime, office_files_worker,
    messenger_runtime, messenger_worker,
    feed_runtime, feed_worker,
    ai_gateway_runtime, ai_gateway_worker;
GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) TO
    crm_core_runtime, crm_core_worker,
    office_files_runtime, office_files_worker,
    messenger_runtime, messenger_worker,
    feed_runtime, feed_worker,
    ai_gateway_runtime, ai_gateway_worker;

-- Anti-Lockout последнего владельца аккаунта (транзакционный advisory xact lock, S09!)
CREATE OR REPLACE FUNCTION access.assert_account_ownership_not_locked_out_v1()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, access, org, pg_temp
AS $$
DECLARE
    v_owners integer;
BEGIN
    PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended('flexcrm.access.anti_lockout_owner', 0));
    SELECT COUNT(DISTINCT m.user_id) INTO v_owners
      FROM access.acc_user_role_assignments ura
      JOIN access.acc_role_permissions rp ON rp.role_id = ura.role_id
      JOIN org.memberships m ON m.user_id = ura.user_id AND m.company_id = ura.company_id
      JOIN org.companies c ON c.id = m.company_id
     WHERE rp.permission_key = 'org.account.manage_ownership'
       AND m.status = 'active'
       AND c.is_root_company = true;

    IF v_owners < 1 THEN
        RAISE EXCEPTION 'anti_lockout_violation: at least one active root company owner required'
            USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END;
$$;
REVOKE ALL ON FUNCTION access.assert_account_ownership_not_locked_out_v1() FROM PUBLIC;

CREATE CONSTRAINT TRIGGER trg_anti_lockout_role_assignments
    AFTER UPDATE OR DELETE ON access.acc_user_role_assignments
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out_v1();
CREATE CONSTRAINT TRIGGER trg_anti_lockout_role_permissions
    AFTER UPDATE OR DELETE ON access.acc_role_permissions
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out_v1();
CREATE CONSTRAINT TRIGGER trg_anti_lockout_org_memberships
    AFTER UPDATE OF status OR DELETE ON org.memberships
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out_v1();
```
