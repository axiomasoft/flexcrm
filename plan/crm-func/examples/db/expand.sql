\set ON_ERROR_STOP on
BEGIN;
SET LOCAL lock_timeout = '2s';
SET LOCAL statement_timeout = '60s';
SET LOCAL search_path = pg_catalog, pg_temp;
DO $guard$
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer / 10000 <> 19
        OR to_regclass('tasks.tasks') IS NULL OR to_regclass('meta.schema_migrations') IS NULL THEN
        RAISE EXCEPTION 'Ожидается клон схемы FlexCRM на PostgreSQL 19, имя *_test';
    END IF;
END
$guard$;

\if :{?feed_and_crm_ddl_applied}
\else
\ir crm-intents.sql
\ir project-feed-scopes.sql
\ir feed-publication-worker.sql
\endif
\ir org-member-removal.sql
\ir project-channel-expand.sql
SET LOCAL ROLE messenger_owner;
CREATE UNIQUE INDEX channel_scopes_company_project_uidx
    ON messenger.channel_scopes (company_id, project_id) WHERE project_id IS NOT NULL;
ALTER TABLE messenger.channel_scopes VALIDATE CONSTRAINT channel_scopes_project_private;
RESET ROLE;

SET LOCAL ROLE crm_core_owner;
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

-- F3.4: та же миграция создаёт ссылки и заменяет локальный CHECK отложенным XOR.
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

ALTER TABLE calendar.events ADD COLUMN all_day_days smallint CHECK (all_day_days BETWEEN 1 AND 366);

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

-- F7.7 · подтверждённые, неизменяемые квитанции имитатора.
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
RESET ROLE;

SET LOCAL ROLE office_files_owner;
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
RESET ROLE;

-- F3.4 использует физические таблицы Messenger. Совместимые views остаются прежней формы.
SET LOCAL ROLE messenger_owner;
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
-- F3.6: отдельные режимы каналов. Существующий ключ user/category и обязательные категории сохраняются.
ALTER TABLE notifications.preferences ADD COLUMN channel_modes jsonb NOT NULL DEFAULT '{}'::jsonb
    CHECK (jsonb_typeof(channel_modes) = 'object');
GRANT UPDATE (channel_modes) ON notifications.preferences TO messenger_runtime;
RESET ROLE;

SET LOCAL ROLE feed_owner;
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
RESET ROLE;

-- Схема создаётся единожды администратором в контуре crm_core.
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

-- Адаптеры авторизации нового продукта могут использовать это безопасное представление.
-- В первой поставке выборку из него выполняет только репозиторий Workflows после предметной проверки.
CREATE VIEW workflows.signing_register WITH (security_invoker = true) AS
SELECT company_id, id, subject_type, subject_id, state, registration_scope_id,
    registration_series, registration_year, registration_no, issued_at
FROM workflows.signing_envelopes WHERE issued_at IS NOT NULL;
RESET ROLE;
\ir policies.sql
\ir project-feed-host-write.sql
\ir standard-feed-host-write.sql
\ir feed-department-provisioning.sql
\ir personal-reminder-worker.sql
COMMIT;
