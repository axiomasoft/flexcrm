# S03.7 — Plane 2 DDL клетки `apps/ai` (`ai`, `ai_agt`, `ai_knk`, `ai_pxm`)

> **Модульный срез спецификации:** [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

#### J. `ai`, `ai_agt`, `ai_knk`, `ai_pxm` (`apps/ai`, владелец `ai_gateway_owner` — единый `ai.ai_catalog_mounts`, `ai_pii_map`, HNSW `halfvec(1024)`)

```sql
-- =============================================================================
-- WAVE 02 (AI): ai, ai_agt, ai_knk, ai_pxm (Owner: ai_gateway_owner)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS ai     AUTHORIZATION ai_gateway_owner;
CREATE SCHEMA IF NOT EXISTS ai_agt AUTHORIZATION ai_gateway_owner;
CREATE SCHEMA IF NOT EXISTS ai_knk AUTHORIZATION ai_gateway_owner;
CREATE SCHEMA IF NOT EXISTS ai_pxm AUTHORIZATION ai_gateway_owner;

-- 1. Единая консолидированная таблица ai.ai_catalog_mounts (закрывает конфликт CF-21!)
-- Объединяет 2026_07_06_000002 и 2026_12_01_000001; runtime имеет только SELECT!
CREATE TABLE ai.ai_catalog_mounts (
    id                         uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id                 uuid        NOT NULL,
    company_id                 uuid        NOT NULL,
    catalog_code               varchar(64) NOT NULL CHECK (catalog_code ~ '^[a-z][a-z0-9_.-]{1,63}$'),
    remote_catalog_tenant_ulid char(26)    COLLATE "C" NOT NULL CHECK (remote_catalog_tenant_ulid ~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'),
    remote_catalog_kb_ulid     char(26)    COLLATE "C" NOT NULL CHECK (remote_catalog_kb_ulid ~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'),
    pinned_snapshot_ulid       char(26)    COLLATE "C" NOT NULL CHECK (pinned_snapshot_ulid ~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'),
    manifest_digest            char(64)    COLLATE "C" NOT NULL CHECK (manifest_digest ~ '^[0-9a-f]{64}$'),
    tariff_feature_key         varchar(64) NOT NULL CHECK (tariff_feature_key ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.enabled$'),
    max_disclosure_mode        text        NOT NULL CHECK (max_disclosure_mode IN ('snippet', 'reference_only', 'citation')),
    state                      text        NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'revoked')),
    mounted_at                 timestamptz NOT NULL DEFAULT clock_timestamp(),
    revoked_at                 timestamptz NULL,
    CONSTRAINT chk_ai_mount_revoked_ts CHECK ((state = 'revoked') = (revoked_at IS NOT NULL)),
    UNIQUE (company_id, catalog_code)
);
CREATE INDEX idx_ai_catalog_mounts_company ON ai.ai_catalog_mounts (company_id, state, catalog_code);

-- 2. 152-ФЗ двухпроходная токенизация ПДн внутри acc_<hex> (ADR-N32)
CREATE TABLE ai.ai_pii_map (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    session_key       uuid        NOT NULL,
    category          varchar(16) NOT NULL CHECK (category IN ('PER', 'TEL', 'EMAIL', 'INN12', 'SNILS', 'PASS', 'CARD', 'ADDR')),
    short_token       varchar(32) COLLATE "C" NOT NULL,
    value_hmac_sha256 bytea       NOT NULL CHECK (octet_length(value_hmac_sha256) = 32),
    ciphertext_xchacha bytea      NOT NULL,
    expires_at        timestamptz NOT NULL,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, session_key, short_token),
    UNIQUE (company_id, session_key, category, value_hmac_sha256)
);
CREATE INDEX idx_ai_pii_map_exp ON ai.ai_pii_map (expires_at);

-- 3. Финансовый CAS-барьер до открытия сокета AgentHub (ADR-N33, S04/S05)
CREATE TABLE ai.ai_llm_dispatch_guards (
    operation_id      uuid        PRIMARY KEY,
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    agent_run_id      uuid        NOT NULL,
    state             text        NOT NULL CHECK (state IN ('dispatched', 'captured', 'released', 'uncertain')),
    receipt_sha256    char(64)    NULL,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    settled_at        timestamptz NULL
);

CREATE TABLE ai.ai_rag_source_bindings (
    id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id          uuid        NOT NULL,
    company_id          uuid        NOT NULL,
    knowkit_source_id   char(26)    COLLATE "C" NOT NULL CHECK (knowkit_source_id ~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'),
    knowkit_revision_id char(26)    COLLATE "C" NOT NULL CHECK (knowkit_revision_id ~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'),
    source_system       text        NOT NULL CHECK (source_system IN ('vaulter', 'crm', 'chatom', 'soc', 'tsk')),
    source_entity_type  text        COLLATE "C" NOT NULL,
    source_entity_id    uuid        NOT NULL,
    folder_ltree        ext.ltree   NULL,
    org_scope_ltree     ext.ltree   NULL,
    acl_principals      text[]      NOT NULL DEFAULT '{}',
    acl_epoch           bigint      NOT NULL DEFAULT 0 CHECK (acl_epoch >= 0),
    taint_level         text        NOT NULL CHECK (taint_level IN ('T_SYSTEM', 'U_INTERNAL_CONTENT', 'U_EXTERNAL_UNTRUSTED')),
    is_tombstoned       boolean     NOT NULL DEFAULT false,
    tombstoned_at       timestamptz NULL,
    source_event_seq    bigint      NOT NULL DEFAULT 0 CHECK (source_event_seq >= 0),
    CHECK (is_tombstoned = (tombstoned_at IS NOT NULL)),
    UNIQUE (company_id, knowkit_revision_id)
) WITH (autovacuum_parallel_workers = 4);
CREATE INDEX idx_ai_rag_acl    ON ai.ai_rag_source_bindings USING gin (acl_principals);
CREATE INDEX idx_ai_rag_source ON ai.ai_rag_source_bindings (company_id, source_system, source_entity_id);

CREATE TABLE ai.ai_taint_sessions (
    run_id            uuid        PRIMARY KEY,
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    taint_level       text        NOT NULL DEFAULT 'T_SYSTEM' CHECK (taint_level IN ('T_SYSTEM', 'U_INTERNAL_CONTENT', 'U_EXTERNAL_UNTRUSTED')),
    escalation_log    jsonb       NOT NULL DEFAULT '[]'::jsonb,
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE ai.v_ai_run_delegations (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    agent_run_id      uuid        NOT NULL,
    vaulter_node_id   uuid        NOT NULL,
    delegated_scopes  text[]      NOT NULL,
    expires_at        timestamptz NOT NULL,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- 4. ai_agt.* (AgenTools Runtime + 2-фазный HITL ConfirmationGate at1:)
CREATE TABLE ai_agt.agt_agent_runs (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    actor_user_id     uuid        NOT NULL,
    active_role_id    uuid        NOT NULL,
    host_scope_hash   char(64)    NOT NULL,
    policy_epoch      bigint      NOT NULL,
    state             text        NOT NULL CHECK (state IN ('queued', 'running', 'waiting_hitl', 'completed', 'failed', 'cancelled')),
    step_count        smallint    NOT NULL DEFAULT 0 CHECK (step_count BETWEEN 0 AND 12),
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    finished_at       timestamptz NULL
);
CREATE INDEX idx_agt_runs_company_actor ON ai_agt.agt_agent_runs (company_id, actor_user_id, created_at DESC);

CREATE TABLE ai_agt.agt_confirmations (
    id                      uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id              uuid        NOT NULL,
    company_id              uuid        NOT NULL,
    run_id                  uuid        NULL REFERENCES ai_agt.agt_agent_runs(id) ON DELETE CASCADE,
    tool_name               varchar(64) NOT NULL CHECK (tool_name ~ '^(?!mcp__)[a-z][a-z0-9_]{2,63}$'),
    idempotency_key_at1     text        NOT NULL UNIQUE CHECK (idempotency_key_at1 LIKE 'at1:%'),
    payload_jcs_sha256      char(64)    NOT NULL CHECK (payload_jcs_sha256 ~ '^[0-9a-f]{64}$'),
    required_capability     text        NOT NULL,
    required_app_slot       varchar(64) NULL,
    host_scope_hash         char(64)    NOT NULL,
    expected_entity_version bigint      NULL,
    taint_escalated         boolean     NOT NULL DEFAULT false,
    diff_preview_json       jsonb       COMPRESSION lz4 NOT NULL,
    state                   text        NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'approved', 'rejected', 'expired', 'committed', 'occ_conflict')),
    approver_user_id        uuid        NULL,
    expires_at              timestamptz NOT NULL,
    decided_at              timestamptz NULL,
    created_at              timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- 5. ai_knk.* (KnowKit RAG: ext.halfvec(1024) + HNSW cosine)
CREATE TABLE ai_knk.knk_documents (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    knowkit_source_id char(26)    COLLATE "C" NOT NULL,
    title             text        NOT NULL,
    status            text        NOT NULL DEFAULT 'indexed' CHECK (status IN ('pending', 'indexed', 'tombstoned')),
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, knowkit_source_id)
);

CREATE TABLE ai_knk.knk_chunks (
    id                uuid             PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid             NOT NULL,
    company_id        uuid             NOT NULL,
    document_id       uuid             NOT NULL REFERENCES ai_knk.knk_documents(id) ON DELETE CASCADE,
    chunk_index       integer          NOT NULL CHECK (chunk_index >= 0),
    content_text      text             COMPRESSION lz4 NOT NULL,
    embedding         ext.halfvec(1024) NOT NULL,
    UNIQUE (document_id, chunk_index)
);
CREATE INDEX idx_knk_chunks_hnsw ON ai_knk.knk_chunks USING hnsw (embedding ext.halfvec_cosine_ops) WITH (m = 16, ef_construction = 64);
CREATE INDEX idx_knk_chunks_company ON ai_knk.knk_chunks (company_id, document_id);

-- 6. ai_pxm.* (Proxyma Egress)
CREATE TABLE ai_pxm.pxm_egress_policies (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    profile_code    text        NOT NULL,
    allowed_domains text[]      NOT NULL,
    auth_strategy   text        NOT NULL CHECK (auth_strategy IN ('oauth2_1_client_credentials', 'oauth2_1_obo_pkce', 'mtls_hmac_proxyma')),
    pii_policy      text        NOT NULL DEFAULT 'mask_strict_152fz' CHECK (pii_policy IN ('mask_strict_152fz', 'deny_pii_fields', 'certified_ru_processor_dpa')),
    UNIQUE (company_id, profile_code)
);

CREATE TABLE ai_pxm.webhook_delivery_receipts (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    profile_code    text        NOT NULL,
    idempotency_key text        NOT NULL UNIQUE,
    http_status     smallint    NULL,
    state           text        NOT NULL CHECK (state IN ('pending', 'delivered', 'uncertain', 'failed')),
    recorded_at     timestamptz NOT NULL DEFAULT clock_timestamp()
);
```

---
