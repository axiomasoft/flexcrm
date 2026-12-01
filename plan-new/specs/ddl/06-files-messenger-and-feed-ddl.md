# S03.6 — Plane 2 DDL клеток `files`, `messenger` (`notifications`) и `feed` (`audit` WORM)

> **Модульный срез спецификации:** [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

#### G. `files` (`apps/files`, владелец `office_files_owner` — `entity_acl_mirrors`, `Principal-Group URN`, 152-ФЗ vs 402-ФЗ `LegalHold`, `DocTemplates`)

```sql
-- =============================================================================
-- WAVE 02 (Files): files (Owner: office_files_owner)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS files AUTHORIZATION office_files_owner;

-- Гибридная синхронизация прав (CF-16: Principal-Group URN + entity_acl_mirrors + 4-векторный pv)
CREATE TABLE files.entity_acl_mirrors (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    entity_type       text        COLLATE "C" NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
    entity_id         uuid        NOT NULL,
    acl_version       bigint      NOT NULL DEFAULT 1 CHECK (acl_version >= 1),
    principal_urns    text[]      NOT NULL DEFAULT '{}', -- urn:flex:project:<id>:owner|..., urn:flex:org:dept:<ltree>
    grants_json       jsonb       COMPRESSION lz4 NOT NULL DEFAULT '[]'::jsonb,
    pv_role_epoch     bigint      NOT NULL DEFAULT 1,
    pv_seat_epoch     bigint      NOT NULL DEFAULT 1,
    pv_acl_epoch      bigint      NOT NULL DEFAULT 1,
    pv_hold_epoch     bigint      NOT NULL DEFAULT 1,
    synced_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, entity_type, entity_id)
);
CREATE INDEX idx_files_acl_mirrors_principals ON files.entity_acl_mirrors USING gin (principal_urns);
CREATE INDEX idx_files_acl_mirrors_company    ON files.entity_acl_mirrors (company_id, entity_type, entity_id);

CREATE TABLE files.acl_principal_memberships (
    account_id    uuid        NOT NULL,
    principal_urn text        NOT NULL,
    user_id       uuid        NOT NULL,
    acl_epoch     bigint      NOT NULL DEFAULT 1,
    updated_at    timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, principal_urn, user_id)
);
CREATE INDEX idx_files_principal_user ON files.acl_principal_memberships (account_id, user_id, principal_urn);

CREATE TABLE files.entity_drives (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL,
    company_id         uuid        NOT NULL,
    drive_profile      text        NOT NULL CHECK (drive_profile IN ('company', 'personal', 'project', 'entity')),
    entity_type        text        COLLATE "C" NOT NULL,
    entity_id          uuid        NOT NULL,
    vaulter_drive_id   uuid        NOT NULL UNIQUE,
    root_folder_id     uuid        NOT NULL,
    acl_seq            bigint      NOT NULL DEFAULT 1,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, entity_type, entity_id)
);

CREATE TABLE files.blob_pointers (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL,
    company_id         uuid        NOT NULL,
    blob_id            uuid        NOT NULL,
    owner_cell         text        NOT NULL CHECK (owner_cell IN ('crm', 'files', 'messenger', 'feed', 'ai')),
    owner_entity_type  text        COLLATE "C" NOT NULL,
    owner_entity_id    uuid        NOT NULL,
    sha256_plain       char(64)    NOT NULL CHECK (sha256_plain ~ '^[0-9a-f]{64}$'),
    byte_size          bigint      NOT NULL CHECK (byte_size > 0),
    mime_type          varchar(127) NOT NULL,
    scan_status        text        NOT NULL CHECK (scan_status IN ('pending', 'clean', 'infected')),
    dek_wrapped        bytea       NULL, -- NULL после крипто-шреддинга Фазы 1 (S12)
    dek_shred_lsn      pg_lsn      NULL,
    subject_person_ids uuid[]      NOT NULL DEFAULT '{}',
    detached_at        timestamptz NULL,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_files_blob_pointers_subjects ON files.blob_pointers USING gin (subject_person_ids);
CREATE INDEX idx_files_blob_pointers_owner    ON files.blob_pointers (account_id, owner_cell, owner_entity_id);

CREATE TABLE files.collab_rooms (
    node_id         uuid        PRIMARY KEY,
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    room_name       text        NOT NULL UNIQUE CHECK (room_name ~ '^[A-Za-z0-9_-]{24,256}$'),
    room_generation bigint      NOT NULL DEFAULT 1,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- 152-ФЗ vs 402-ФЗ Legal Hold (SoD CHECK + запрет DELETE, ADR-N27, S12)
CREATE TABLE files.legal_holds (
    id                       uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id               uuid        NOT NULL,
    company_id               uuid        NOT NULL,
    scope_type               text        NOT NULL CHECK (scope_type IN ('node', 'folder_subtree', 'entity_drive')),
    scope_id                 uuid        NOT NULL,
    hold_category            text        NOT NULL CHECK (hold_category IN (
        '402fz_accounting_primary', 'litigation', 'tax_audit', 'regulatory_investigation'
    )),
    legal_basis_code         text        NOT NULL,
    reason                   text        NOT NULL CHECK (char_length(reason) >= 15),
    status                   text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'released', 'expired')),
    placed_by_user_id        uuid        NOT NULL,
    placed_at                timestamptz NOT NULL DEFAULT clock_timestamp(),
    retain_until             timestamptz NULL,
    released_by_user_id      uuid        NULL,
    dual_control_approver_id uuid        NULL,
    release_reason           text        NULL,
    released_at              timestamptz NULL,
    CONSTRAINT chk_legal_hold_sod CHECK (
        released_by_user_id IS NULL OR (
            released_by_user_id <> placed_by_user_id
            AND dual_control_approver_id IS NOT NULL
            AND dual_control_approver_id <> released_by_user_id
            AND char_length(COALESCE(release_reason, '')) >= 20
        )
    )
);
CREATE INDEX idx_files_legal_holds_active ON files.legal_holds (account_id, scope_type, scope_id) WHERE status = 'active';

CREATE TABLE files.erasure_jobs (
    id                    uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id            uuid        NOT NULL,
    orchestrator_run_id   uuid        NOT NULL UNIQUE,
    subject_person_id     uuid        NULL,
    legal_basis           text        NOT NULL,
    statutory_deadline_at timestamptz NOT NULL,
    state                 text        NOT NULL CHECK (state IN (
        'nothing_matched', 'awaiting_pitr_horizon', 's3_purging', 'completed',
        'blocked_by_legal_hold', 'partially_completed_blocked_by_hold', 'failed_retryable'
    )),
    pitr_safe_after       timestamptz NULL,
    rkn179_log_extract    jsonb       COMPRESSION lz4 NULL,
    rkn179_act_node_id    uuid        NULL,
    created_at            timestamptz NOT NULL DEFAULT clock_timestamp(),
    completed_at          timestamptz NULL
);

CREATE TABLE files.erasure_job_items (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    erasure_job_id  uuid        NOT NULL REFERENCES files.erasure_jobs(id) ON DELETE CASCADE,
    target_type     text        NOT NULL CHECK (target_type IN ('node', 'blob_pointer')),
    target_id       uuid        NOT NULL,
    state           text        NOT NULL CHECK (state IN ('pending_eval', 'blocked_by_legal_hold', 'dek_shredded', 's3_purged')),
    blocking_hold_ids uuid[]    NOT NULL DEFAULT '{}',
    dek_shred_lsn   pg_lsn      NULL,
    purged_at       timestamptz NULL,
    UNIQUE (erasure_job_id, target_type, target_id)
);

CREATE TABLE files.doc_templates (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    code            text        NOT NULL,
    engine          text        NOT NULL CHECK (engine IN ('typst', 'libreoffice_docx')),
    entity_type     text        COLLATE "C" NOT NULL,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, code)
);

CREATE TABLE files.doc_template_versions (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    template_id     uuid        NOT NULL REFERENCES files.doc_templates(id) ON DELETE CASCADE,
    version_no      integer     NOT NULL CHECK (version_no >= 1),
    source_blob_id  uuid        NOT NULL,
    variables_schema jsonb      COMPRESSION lz4 NOT NULL,
    UNIQUE (template_id, version_no)
);

CREATE TABLE files.doc_render_jobs (
    id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id          uuid        NOT NULL,
    company_id          uuid        NOT NULL,
    template_version_id uuid        NOT NULL REFERENCES files.doc_template_versions(id) ON DELETE RESTRICT,
    target_entity_type  text        COLLATE "C" NOT NULL,
    target_entity_id    uuid        NOT NULL,
    output_format       text        NOT NULL CHECK (output_format IN ('pdf_a2b', 'docx')),
    status              text        NOT NULL CHECK (status IN ('queued', 'rendering', 'committed', 'failed')),
    result_node_id      uuid        NULL,
    created_at          timestamptz NOT NULL DEFAULT clock_timestamp()
);
```

#### H. `messenger` и `notifications` (`apps/messenger`, владелец `messenger_owner` — 4-state subscriptions, whisper barrier, S05 digests)

```sql
-- =============================================================================
-- WAVE 02 (Messenger): messenger, notifications (Owner: messenger_owner)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS messenger     AUTHORIZATION messenger_owner;
CREATE SCHEMA IF NOT EXISTS notifications AUTHORIZATION messenger_owner;

-- 1. Каналы сущностей (CF-15: read_only_merged без смешения истории)
CREATE TABLE messenger.msg_entity_channels (
    id                    uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id            uuid        NOT NULL,
    company_id            uuid        NOT NULL,
    company_path          ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    entity_type           text        COLLATE "C" NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
    entity_id             uuid        NOT NULL,
    space_id              uuid        NOT NULL UNIQUE,
    authority_cell        text        COLLATE "C" NOT NULL DEFAULT 'crm' CHECK (authority_cell IN ('central', 'crm', 'files', 'messenger', 'feed', 'ai')),
    tariff_slot           varchar(64) NULL CHECK (tariff_slot IS NULL OR tariff_slot ~ '^(plan|app):[a-z][a-z0-9_]{1,47}$'),
    requires_app_seat     boolean     NOT NULL DEFAULT false,
    authority_acl_version bigint      NOT NULL DEFAULT 1 CHECK (authority_acl_version >= 0),
    history_visibility    text        NOT NULL DEFAULT 'shared' CHECK (history_visibility IN ('shared', 'joined')),
    channel_state         text        NOT NULL DEFAULT 'active' CHECK (channel_state IN ('active', 'read_only_merged', 'archived', 'erased')),
    merged_into_channel_id uuid       NULL REFERENCES messenger.msg_entity_channels(id) ON DELETE SET NULL,
    created_at            timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at            timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT chk_msg_channel_seat_slot CHECK (NOT requires_app_seat OR tariff_slot IS NOT NULL),
    CONSTRAINT chk_msg_merged_target CHECK ((channel_state = 'read_only_merged') = (merged_into_channel_id IS NOT NULL)),
    UNIQUE (company_id, entity_type, entity_id)
);
CREATE INDEX idx_msg_entity_channels_slot ON messenger.msg_entity_channels (company_id, tariff_slot, channel_state);

-- 2. 4-фазный автомат подписок (ADR-N28: active | suspended_by_role | suspended_by_seat | revoked)
CREATE TABLE messenger.entity_subscriptions (
    id                      uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id              uuid        NOT NULL,
    company_id              uuid        NOT NULL,
    company_path            ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    channel_id              uuid        NOT NULL REFERENCES messenger.msg_entity_channels(id) ON DELETE CASCADE,
    actor_id                uuid        NOT NULL,
    access_state            text        NOT NULL DEFAULT 'active' CHECK (access_state IN (
        'active', 'suspended_by_role', 'suspended_by_seat', 'revoked'
    )),
    last_verified_role_id   uuid        NOT NULL,
    granted_at_acl_version  bigint      NOT NULL DEFAULT 1,
    revoked_at_acl_version  bigint      NULL,
    regranted_at_acl_version bigint     NULL,
    visible_from_message_id uuid        NULL,
    last_read_message_id    uuid        NULL,
    is_muted                boolean     NOT NULL DEFAULT false,
    notification_level      text        NOT NULL DEFAULT 'all' CHECK (notification_level IN ('all', 'mentions_only', 'none')),
    created_at              timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at              timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT chk_sub_revoked_version CHECK (access_state <> 'revoked' OR revoked_at_acl_version IS NOT NULL),
    UNIQUE (channel_id, actor_id)
);
CREATE INDEX idx_entity_subs_active_fanout
    ON messenger.entity_subscriptions (company_id, channel_id, notification_level)
    WHERE access_state = 'active' AND is_muted = false;
CREATE INDEX idx_entity_subs_actor_state
    ON messenger.entity_subscriptions (company_id, actor_id, access_state);

-- 3. Сообщения + схемный барьер internal_whisper перед Proxyma (ADR-N28)
CREATE TABLE messenger.msg_messages (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    channel_id      uuid        NOT NULL REFERENCES messenger.msg_entity_channels(id) ON DELETE CASCADE,
    author_actor_id uuid        NULL,
    visibility      text        NOT NULL DEFAULT 'internal_only' CHECK (visibility IN ('internal_only', 'internal_whisper', 'external_client')),
    security_taint  text        NOT NULL DEFAULT 'internal_verified' CHECK (security_taint IN ('internal_verified', 'untrusted_external')),
    body_text       text        NOT NULL,
    structured_blocks jsonb     COMPRESSION lz4 NOT NULL DEFAULT '[]'::jsonb,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (id, visibility)
);
CREATE INDEX idx_msg_messages_channel_id ON messenger.msg_messages (company_id, channel_id, id DESC);

CREATE OR REPLACE FUNCTION messenger.forbid_message_visibility_mutation_v1()
RETURNS trigger
LANGUAGE plpgsql
SET search_path = pg_catalog, messenger, pg_temp
AS $$
BEGIN
    IF NEW.visibility IS DISTINCT FROM OLD.visibility THEN
        RAISE EXCEPTION 'Message visibility is immutable after insert' USING ERRCODE = '42501';
    END IF;
    RETURN NEW;
END;
$$;
REVOKE ALL ON FUNCTION messenger.forbid_message_visibility_mutation_v1() FROM PUBLIC;
CREATE TRIGGER trg_forbid_message_visibility_mutation
    BEFORE UPDATE ON messenger.msg_messages
    FOR EACH ROW EXECUTE FUNCTION messenger.forbid_message_visibility_mutation_v1();

CREATE TABLE messenger.msg_omnichannel_egress_intents (
    id                     uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id             uuid        NOT NULL,
    company_id             uuid        NOT NULL,
    channel_id             uuid        NOT NULL REFERENCES messenger.msg_entity_channels(id) ON DELETE CASCADE,
    message_id             uuid        NOT NULL,
    message_visibility     text        NOT NULL CHECK (message_visibility = 'external_client'),
    external_provider      text        NOT NULL,
    external_recipient_ref text        NOT NULL,
    idempotency_key        text        NOT NULL UNIQUE,
    state                  text        NOT NULL DEFAULT 'pending' CHECK (state IN (
        'pending', 'leased', 'sent', 'uncertain', 'failed_permanent', 'suppressed_suspended'
    )),
    lease_token            uuid        NULL,
    lease_expires_at       timestamptz NULL,
    provider_message_id    text        NULL,
    created_at             timestamptz NOT NULL DEFAULT clock_timestamp(),
    -- Необходной схемный барьер: internal_whisper / internal_only физически не может попасть в egress!
    FOREIGN KEY (message_id, message_visibility) REFERENCES messenger.msg_messages (id, visibility) ON DELETE RESTRICT
);

-- 4. Стирание ПДн и исходящие вебхуки (вынесены из apps/feed в messenger, ADR-N07/N34)
CREATE TABLE messenger.msg_erasure_jobs (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    subject_person_id uuid        NOT NULL,
    state             text        NOT NULL CHECK (state IN ('queued', 'running', 'completed', 'blocked_by_hold')),
    lease_token       text        NULL,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    completed_at      timestamptz NULL
);

CREATE TABLE messenger.msg_erasure_receipts (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    erasure_job_id  uuid        NOT NULL REFERENCES messenger.msg_erasure_jobs(id) ON DELETE RESTRICT,
    redacted_count  integer     NOT NULL CHECK (redacted_count >= 0),
    receipt_sha256  char(64)    NOT NULL,
    issued_at       timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE messenger.webhook_subscriptions (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    company_id        uuid        NOT NULL,
    endpoint_url      text        NOT NULL CHECK (endpoint_url LIKE 'https://%'),
    event_types       text[]      NOT NULL,
    signing_secret_enc bytea      NOT NULL,
    status            text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'paused', 'disabled')),
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE messenger.webhook_deliveries (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    subscription_id uuid        NOT NULL REFERENCES messenger.webhook_subscriptions(id) ON DELETE CASCADE,
    event_id        uuid        NOT NULL,
    state           text        NOT NULL CHECK (state IN ('pending', 'leased', 'delivered', 'uncertain', 'dlq')),
    attempt_count   smallint    NOT NULL DEFAULT 0,
    next_retry_at   timestamptz NOT NULL DEFAULT clock_timestamp(),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (subscription_id, event_id)
);

-- 5. notifications.* (S05 Digest Pipeline)
CREATE TABLE notifications.ntf_inbox_items (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL,
    company_id         uuid        NOT NULL,
    recipient_actor_id uuid        NOT NULL,
    category           text        NOT NULL,
    entity_type        text        COLLATE "C" NULL,
    entity_id          uuid        NULL,
    payload_json       jsonb       COMPRESSION lz4 NOT NULL,
    read_at            timestamptz NULL,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_ntf_inbox_unread
    ON notifications.ntf_inbox_items (company_id, recipient_actor_id, id DESC) WHERE read_at IS NULL;

CREATE TABLE notifications.ntf_digest_buckets (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL,
    company_id         uuid        NOT NULL,
    recipient_actor_id uuid        NOT NULL,
    window_start_at    timestamptz NOT NULL,
    flush_after_at     timestamptz NOT NULL,
    status             text        NOT NULL DEFAULT 'collecting' CHECK (status IN ('collecting', 'intent_created', 'flushed', 'suppressed_empty')),
    items_jsonb        jsonb       COMPRESSION lz4 NOT NULL DEFAULT '[]'::jsonb,
    total_events_count integer     NOT NULL DEFAULT 0 CHECK (total_events_count >= 0),
    UNIQUE (company_id, recipient_actor_id, window_start_at, flush_after_at)
);
CREATE INDEX idx_ntf_digest_due ON notifications.ntf_digest_buckets (company_id, flush_after_at) WHERE status = 'collecting';

CREATE TABLE notifications.ntf_email_intents (
    id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id           uuid        NOT NULL,
    company_id           uuid        NOT NULL,
    bucket_id            uuid        NOT NULL REFERENCES notifications.ntf_digest_buckets(id) ON DELETE CASCADE,
    recipient_actor_id   uuid        NOT NULL,
    recipient_email      text        NOT NULL,
    idempotency_key      text        NOT NULL UNIQUE,
    state                text        NOT NULL DEFAULT 'pending' CHECK (state IN (
        'pending', 'leased', 'sent', 'uncertain', 'failed_permanent', 'suppressed_suspended'
    )),
    lease_token          uuid        NULL,
    lease_expires_at     timestamptz NULL,
    attempt_count        smallint    NOT NULL DEFAULT 0,
    rendered_subject     text        NOT NULL,
    rendered_payload_jsonb jsonb     COMPRESSION lz4 NOT NULL,
    provider_message_id  text        NULL,
    next_retry_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    sent_at              timestamptz NULL,
    created_at           timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_ntf_email_intents_retry
    ON notifications.ntf_email_intents (company_id, next_retry_at)
    WHERE state IN ('pending', 'leased', 'uncertain');
```

#### I. `feed` и `audit` (`apps/feed`, владелец `feed_owner` — WORM `audit.audit_log` + `SECURITY DEFINER` + PG 19 `MAINTAIN`)

```sql
-- =============================================================================
-- WAVE 02 (Feed & Audit): feed, audit (Owner: feed_owner | Развязка V1!)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS feed  AUTHORIZATION feed_owner;
CREATE SCHEMA IF NOT EXISTS audit AUTHORIZATION feed_owner;

-- 1. feed.* (SocKit корпоративная лента, 0 зависимости от messenger)
CREATE TABLE feed.sck_posts (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    feed_group_id   uuid        NULL, -- Opaque ref to projects.projects(feed_group_id)
    author_user_id  uuid        NOT NULL,
    post_kind       text        NOT NULL CHECK (post_kind IN ('post', 'announcement', 'poll', 'system_activity')),
    title           text        NULL,
    body_json       jsonb       COMPRESSION lz4 NOT NULL,
    pinned_until    timestamptz NULL,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_feed_posts_company_group ON feed.sck_posts (company_id, feed_group_id, id DESC);

CREATE TABLE feed.sck_polls (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    post_id         uuid        NOT NULL REFERENCES feed.sck_posts(id) ON DELETE CASCADE,
    question        text        NOT NULL,
    options_json    jsonb       NOT NULL,
    is_anonymous    boolean     NOT NULL DEFAULT false,
    closes_at       timestamptz NULL
);

CREATE TABLE feed.sck_poll_votes (
    poll_id         uuid        NOT NULL REFERENCES feed.sck_polls(id) ON DELETE CASCADE,
    company_id      uuid        NOT NULL,
    voter_user_id   uuid        NOT NULL,
    option_ids      text[]      NOT NULL,
    voted_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (poll_id, voter_user_id)
);

-- 2. audit.audit_log (WORM, владелец feed_owner, MAINTAIN -> feed_maintenance, 0 migrator∈maintenance!)
CREATE TABLE audit.audit_log (
    id                  uuid           NOT NULL DEFAULT pg_catalog.uuidv7(),
    seq                 bigint         GENERATED ALWAYS AS IDENTITY,
    created_at          timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    tx_id               xid8           NOT NULL DEFAULT pg_current_xact_id(),
    account_id          uuid           NOT NULL,
    company_id          uuid           NULL,
    actor_json          jsonb          NOT NULL,
    action              text           NOT NULL CHECK (length(action) <= 128 AND action ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,5}$'),
    entity_type         text           COLLATE "C" NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
    entity_id           uuid           NOT NULL,
    before_diff         jsonb          NULL CHECK (before_diff IS NULL OR before_diff = '{"changed":true,"redacted":"pii_v1"}'::jsonb),
    after_diff          jsonb          NULL CHECK (after_diff  IS NULL OR after_diff  = '{"changed":true,"redacted":"pii_v1"}'::jsonb),
    operation_id        uuid           NOT NULL,
    traceparent         text           NULL CHECK (traceparent IS NULL OR traceparent ~ '^00-[a-f0-9]{32}-[a-f0-9]{16}-[a-f0-9]{2}$'),
    redaction_version   smallint       NOT NULL DEFAULT 1,
    leaf_hash           bytea          NOT NULL CHECK (octet_length(leaf_hash) = 32),
    pii_diff_ciphertext bytea          NULL CHECK (pii_diff_ciphertext IS NULL OR octet_length(pii_diff_ciphertext) BETWEEN 1 AND 65536),
    pii_subject_key_id  uuid           NULL,
    CONSTRAINT chk_audit_pii_pair CHECK ((pii_diff_ciphertext IS NULL) = (pii_subject_key_id IS NULL)),
    PRIMARY KEY (created_at, seq),
    UNIQUE (created_at, id)
) PARTITION BY RANGE (created_at);

CREATE INDEX idx_audit_log_brin_time  ON audit.audit_log USING brin (created_at, seq) WITH (pages_per_range = 32, autosummarize = on);
CREATE INDEX idx_audit_log_tx_seq     ON audit.audit_log (tx_id, seq);
CREATE INDEX idx_audit_log_company    ON audit.audit_log (company_id, created_at DESC, seq DESC);

-- N-1 совместимый VIEW с обязательным security_invoker = true (ADR-N10, V6)
CREATE VIEW audit.sys_audit_log WITH (security_invoker = true) AS
    SELECT id, seq, created_at, tx_id, account_id, company_id, actor_json, action, entity_type, entity_id,
           before_diff, after_diff, operation_id, traceparent, redaction_version, leaf_hash,
           pii_diff_ciphertext, pii_subject_key_id
      FROM audit.audit_log;

-- WORM-триггер (в PG 19 автоматически наследуется всеми присоединёнными партициями!)
CREATE OR REPLACE FUNCTION audit.prevent_worm_mutation_v1()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, audit, pg_temp
AS $$
BEGIN
    RAISE EXCEPTION 'audit.audit_log is strictly WORM (append-only)' USING ERRCODE = '55000';
END;
$$;
REVOKE ALL ON FUNCTION audit.prevent_worm_mutation_v1() FROM PUBLIC;

CREATE TRIGGER trg_audit_log_worm_row
    BEFORE UPDATE OR DELETE ON audit.audit_log
    FOR EACH ROW EXECUTE FUNCTION audit.prevent_worm_mutation_v1();
CREATE TRIGGER trg_audit_log_worm_stmt
    BEFORE UPDATE OR DELETE OR TRUNCATE ON audit.audit_log
    FOR EACH STATEMENT EXECUTE FUNCTION audit.prevent_worm_mutation_v1();

CREATE OR REPLACE FUNCTION audit.require_current_audit_month_v1()
RETURNS trigger
LANGUAGE plpgsql
SET search_path = pg_catalog, audit, pg_temp
AS $$
BEGIN
    IF current_user IN ('feed_runtime', 'feed_worker') AND (
        date_trunc('month', NEW.created_at, 'UTC') <> date_trunc('month', clock_timestamp(), 'UTC')
        OR NEW.tx_id IS DISTINCT FROM pg_current_xact_id()
    ) THEN
        RAISE EXCEPTION 'Audit inserts require current UTC month and current tx_id' USING ERRCODE = '42501';
    END IF;
    RETURN NEW;
END;
$$;
REVOKE ALL ON FUNCTION audit.require_current_audit_month_v1() FROM PUBLIC;
CREATE TRIGGER trg_audit_log_insert_month
    BEFORE INSERT ON audit.audit_log
    FOR EACH ROW EXECUTE FUNCTION audit.require_current_audit_month_v1();

-- Merkle-якорение, архивация и сертификаты 152-ФЗ
CREATE TABLE audit.audit_merkle_roots (
    seal_seq            bigint         GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    account_id          uuid           NOT NULL,
    partition_name      text           NOT NULL,
    tx_id_min           xid8           NOT NULL,
    tx_id_max           xid8           NOT NULL,
    seq_min             bigint         NOT NULL,
    seq_max             bigint         NOT NULL,
    leaf_count          integer        NOT NULL CHECK (leaf_count BETWEEN 1 AND 10000),
    merkle_root         bytea          NOT NULL CHECK (octet_length(merkle_root) = 32),
    prev_chain_hash     bytea          NOT NULL CHECK (octet_length(prev_chain_hash) = 32),
    chain_hash          bytea          NOT NULL UNIQUE CHECK (octet_length(chain_hash) = 32),
    signing_key_id      text           NOT NULL,
    ed25519_signature   bytea          NOT NULL CHECK (octet_length(ed25519_signature) = 64),
    external_anchor_ref text           NOT NULL CHECK (length(external_anchor_ref) BETWEEN 1 AND 1024),
    sealed_at           timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (partition_name, tx_id_max, seq_max),
    CHECK (ROW(tx_id_min, seq_min) <= ROW(tx_id_max, seq_max))
);

CREATE TABLE audit.audit_merkle_members (
    event_id       uuid           NOT NULL,
    created_at     timestamptz(6) NOT NULL,
    account_id     uuid           NOT NULL,
    company_id     uuid           NULL,
    seal_seq       bigint         NOT NULL REFERENCES audit.audit_merkle_roots(seal_seq) ON DELETE RESTRICT,
    leaf_index     integer        NOT NULL CHECK (leaf_index >= 0),
    inclusion_path jsonb          NOT NULL,
    PRIMARY KEY (event_id, created_at),
    UNIQUE (seal_seq, leaf_index)
);

CREATE TABLE audit.audit_archive_manifest (
    id                    uuid           PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id            uuid           NOT NULL,
    partition_name        text           NOT NULL UNIQUE,
    range_from            timestamptz(6) NOT NULL,
    range_to              timestamptz(6) NOT NULL,
    row_count             bigint         NOT NULL CHECK (row_count >= 0),
    final_seal_seq        bigint         NULL REFERENCES audit.audit_merkle_roots(seal_seq),
    s3_uri                text           NOT NULL,
    s3_object_lock_until  timestamptz(6) NOT NULL,
    sha256_zstd_jsonl     bytea          NOT NULL CHECK (octet_length(sha256_zstd_jsonl) = 32),
    signing_key_id        text           NOT NULL,
    ed25519_signature     bytea          NOT NULL CHECK (octet_length(ed25519_signature) = 64),
    archived_at           timestamptz(6) NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE audit.legal_holds (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    partition_name    text        NULL,
    legal_basis_code  text        NOT NULL,
    status            text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'released')),
    retain_until      timestamptz NULL,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE audit.erasure_certificates (
    certificate_id       uuid           PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id           uuid           NOT NULL,
    company_id           uuid           NULL,
    subject_hash_sha256  bytea          NOT NULL CHECK (octet_length(subject_hash_sha256) = 32),
    legal_basis          text           NOT NULL,
    erasure_method       text           NOT NULL,
    affected_categories  text[]         NOT NULL,
    operator_identity_id uuid           NOT NULL,
    merkle_anchor_seq    bigint         NOT NULL REFERENCES audit.audit_merkle_roots(seal_seq),
    retain_until         timestamptz(6) NOT NULL DEFAULT clock_timestamp() + interval '3 years',
    erased_at            timestamptz(6) NOT NULL DEFAULT clock_timestamp()
);

-- SECURITY DEFINER API для feed_maintenance (создание партиций без владения и без migrator∈maintenance!)
CREATE OR REPLACE FUNCTION audit.ensure_partition_v1(p_month date)
RETURNS text
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, audit, pg_temp
AS $$
DECLARE
    v_start     timestamptz;
    v_end       timestamptz;
    v_part_name text;
BEGIN
    IF current_user NOT IN ('feed_owner', 'feed_maintenance', 'feed_migrator') THEN
        RAISE EXCEPTION 'Unauthorized partition management caller: %', current_user USING ERRCODE = '42501';
    END IF;
    v_start     := date_trunc('month', p_month::timestamptz AT TIME ZONE 'UTC') AT TIME ZONE 'UTC';
    v_end       := v_start + interval '1 month';
    v_part_name := format('audit_log_%s', to_char(v_start AT TIME ZONE 'UTC', 'YYYY_MM'));

    IF to_regclass(format('audit.%I', v_part_name)) IS NOT NULL THEN
        RETURN v_part_name;
    END IF;

    EXECUTE format('CREATE TABLE audit.%I (LIKE audit.audit_log INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING INDEXES)', v_part_name);
    EXECUTE format('ALTER TABLE audit.%I ADD CONSTRAINT %I CHECK (created_at >= %L AND created_at < %L)',
                   v_part_name, v_part_name || '_bounds_chk', v_start, v_end);
    EXECUTE format('ALTER TABLE audit.%I ENABLE ROW LEVEL SECURITY', v_part_name);
    EXECUTE format('ALTER TABLE audit.%I FORCE ROW LEVEL SECURITY', v_part_name);
    EXECUTE format('REVOKE ALL ON TABLE audit.%I FROM PUBLIC, feed_runtime, feed_worker', v_part_name);
    EXECUTE format('GRANT MAINTAIN ON TABLE audit.%I TO feed_maintenance', v_part_name);
    EXECUTE format('GRANT SELECT ON TABLE audit.%I TO flexcrm_archiver', v_part_name);

    -- 4-command deny-all leaf policies + 1 maintenance policy (V5 + V8!)
    EXECUTE format('CREATE POLICY %I ON audit.%I FOR SELECT TO feed_runtime, feed_worker USING (false)', v_part_name || '_leaf_select_rls', v_part_name);
    EXECUTE format('CREATE POLICY %I ON audit.%I FOR INSERT TO feed_runtime, feed_worker WITH CHECK (false)', v_part_name || '_leaf_insert_rls', v_part_name);
    EXECUTE format('CREATE POLICY %I ON audit.%I FOR UPDATE TO feed_runtime, feed_worker USING (false) WITH CHECK (false)', v_part_name || '_leaf_update_rls', v_part_name);
    EXECUTE format('CREATE POLICY %I ON audit.%I FOR DELETE TO feed_runtime, feed_worker USING (false)', v_part_name || '_leaf_delete_rls', v_part_name);
    EXECUTE format('CREATE POLICY %I ON audit.%I AS PERMISSIVE FOR ALL TO feed_maintenance USING (true) WITH CHECK (true)', v_part_name || '_leaf_maint_rls', v_part_name);

    EXECUTE format('ALTER TABLE audit.audit_log ATTACH PARTITION audit.%I FOR VALUES FROM (%L) TO (%L)', v_part_name, v_start, v_end);
    EXECUTE format('ALTER TABLE audit.%I DROP CONSTRAINT %I', v_part_name, v_part_name || '_bounds_chk');
    RETURN v_part_name;
END;
$$;
REVOKE ALL ON FUNCTION audit.ensure_partition_v1(date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION audit.ensure_partition_v1(date) TO feed_maintenance, feed_migrator;

-- S12 PITR + LegalHold барьер перед вне-транзакционным DETACH PARTITION CONCURRENTLY
CREATE OR REPLACE FUNCTION audit.assert_partition_detachable_v1(
    p_part_name text, p_pitr_window interval DEFAULT interval '35 days'
) RETURNS boolean
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = pg_catalog, audit, ext, pg_temp
AS $$
DECLARE
    v_upper_bound timestamptz;
    v_tenant_hold boolean;
    v_audit_holds integer;
    v_archived    boolean;
BEGIN
    IF p_part_name !~ '^audit_log_[0-9]{4}_[0-9]{2}$' THEN
        RAISE EXCEPTION 'Invalid audit partition name: %', p_part_name USING ERRCODE = '22023';
    END IF;
    v_upper_bound := (to_date(substring(p_part_name from 11), 'YYYY_MM') + interval '1 month')::timestamptz;

    IF v_upper_bound >= clock_timestamp() - p_pitr_window THEN
        RAISE EXCEPTION 'S12 PITR window not elapsed for partition % (upper_bound=%)', p_part_name, v_upper_bound USING ERRCODE = '55000';
    END IF;

    SELECT legal_hold_active INTO v_tenant_hold FROM public.tenant_binding WHERE binding_id = 1;
    IF COALESCE(v_tenant_hold, true) THEN
        RAISE EXCEPTION 'S12 tenant legal_hold_active blocks partition detach' USING ERRCODE = '55000';
    END IF;

    SELECT COUNT(*) INTO v_audit_holds FROM audit.legal_holds
     WHERE status = 'active' AND (partition_name IS NULL OR partition_name = p_part_name);
    IF v_audit_holds > 0 THEN
        RAISE EXCEPTION 'S12 active audit.legal_holds block detach of %', p_part_name USING ERRCODE = '55000';
    END IF;

    SELECT EXISTS (SELECT 1 FROM audit.audit_archive_manifest WHERE partition_name = p_part_name) INTO v_archived;
    IF NOT v_archived THEN
        RAISE EXCEPTION 'S12 archive manifest receipt missing for %', p_part_name USING ERRCODE = '55000';
    END IF;

    RETURN true;
END;
$$;
REVOKE ALL ON FUNCTION audit.assert_partition_detachable_v1(text, interval) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION audit.assert_partition_detachable_v1(text, interval) TO feed_maintenance, feed_migrator;

-- Гранты MAINTAIN и append-only на audit.audit_log
GRANT MAINTAIN ON TABLE audit.audit_log TO feed_maintenance;
GRANT SELECT, INSERT ON TABLE audit.audit_log TO feed_runtime, feed_worker;
GRANT SELECT ON TABLE audit.audit_log TO flexcrm_archiver;
```
