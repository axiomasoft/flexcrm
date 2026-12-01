-- Host-managed AgenTools PostgreSQL 0.1.0 schema, source revision 1a976aceda20a2b61456e10b479806dd6ed5f005.

-- 0001_intake.sql
-- Platform technical persistence only; no transcript, money ledger or profile publisher.
-- Opaque refs/hashes never authorize reads or effects. No nullable global tenant namespace.
CREATE FUNCTION platform_version_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id OR NEW.id IS DISTINCT FROM OLD.id
       OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
        RAISE EXCEPTION 'immutable row identity' USING ERRCODE = '23514';
    END IF;
    IF NEW.version <> OLD.version + 1 THEN
        RAISE EXCEPTION 'version must advance exactly once' USING ERRCODE = '23514';
    END IF;
    NEW.updated_at := clock_timestamp();
    RETURN NEW;
END $$;
-- Prevent changing any accepted identity/hash/pin in place, including upserts.
CREATE FUNCTION platform_identity_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
DECLARE field text;
BEGIN
    FOREACH field IN ARRAY TG_ARGV LOOP
        IF to_jsonb(NEW)->field IS DISTINCT FROM to_jsonb(OLD)->field THEN
            RAISE EXCEPTION 'accepted identity conflict' USING ERRCODE = '23505';
        END IF;
    END LOOP;
    RETURN NEW;
END $$;

CREATE TABLE instances (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    config_ref text NOT NULL,
    config_hash text NOT NULL CHECK (config_hash ~ '^[0-9a-f]{64}$'),
    registry_hash text NOT NULL CHECK (registry_hash ~ '^[0-9a-f]{64}$')
);

CREATE TRIGGER version_guard BEFORE UPDATE ON instances FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON instances FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('config_ref', 'config_hash', 'registry_hash');

CREATE TABLE sessions (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    instance_id text NOT NULL,
    bundle_ref text NOT NULL,
    bundle_hash text NOT NULL CHECK (bundle_hash ~ '^[0-9a-f]{64}$'),
    history_ref text,
    FOREIGN KEY (tenant_id, instance_id) REFERENCES instances(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON sessions FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON sessions FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('instance_id', 'bundle_ref', 'bundle_hash');

CREATE TABLE turns (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    session_id text NOT NULL,
    source text NOT NULL CHECK (source <> ''),
    source_event_key text NOT NULL CHECK (source_event_key <> ''),
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    input_ref text NOT NULL,
    UNIQUE (tenant_id, source, source_event_key),
    FOREIGN KEY (tenant_id, session_id) REFERENCES sessions(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON turns FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON turns FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('session_id', 'source', 'source_event_key', 'payload_hash', 'input_ref');

CREATE TABLE runs (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    turn_id text NOT NULL,
    status text NOT NULL DEFAULT 'accepted' CHECK (status IN ('accepted','preparing','running','waiting_action','waiting_confirmation','waiting_external','cancelling','cancelled','completed','failed')),
    claim_owner text,
    lease_until timestamptz,
    fencing_epoch bigint NOT NULL DEFAULT 0 CHECK (fencing_epoch >= 0),
    checkpoint jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(checkpoint) = 'object' AND octet_length(checkpoint::text) <= 16384),
    terminal_code text,
    CHECK ((claim_owner IS NULL) = (lease_until IS NULL)),
    CHECK ((status IN ('completed','failed','cancelled')) = (terminal_code IS NOT NULL)),
    FOREIGN KEY (tenant_id, turn_id) REFERENCES turns(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON runs FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON runs FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('turn_id');

CREATE UNIQUE INDEX runs_one_active_per_turn ON runs(tenant_id, turn_id) WHERE status NOT IN ('completed','failed','cancelled');

CREATE TABLE run_steps (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    run_id text NOT NULL,
    step_key text NOT NULL,
    action_ref text,
    state_ref text,
    UNIQUE (tenant_id, run_id, step_key),
    FOREIGN KEY (tenant_id, run_id) REFERENCES runs(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON run_steps FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON run_steps FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('run_id', 'step_key');

CREATE TABLE inbox (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    source text NOT NULL,
    source_event_key text NOT NULL,
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    turn_id text NOT NULL,
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','completed','deadletter','unknown')),
    available_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    deadline_at timestamptz NOT NULL DEFAULT (clock_timestamp() + interval '1 day'),
    attempt_count integer NOT NULL DEFAULT 0 CHECK (attempt_count >= 0),
    max_attempts integer NOT NULL DEFAULT 8 CHECK (max_attempts > 0),
    claim_owner text,
    claimed_until timestamptz,
    fencing_epoch bigint NOT NULL DEFAULT 0 CHECK (fencing_epoch >= 0),
    CHECK ((claim_owner IS NULL) = (claimed_until IS NULL)),
    CHECK (attempt_count <= max_attempts AND deadline_at >= created_at),
    UNIQUE (tenant_id, source, source_event_key),
    FOREIGN KEY (tenant_id, turn_id) REFERENCES turns(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON inbox FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON inbox FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('source', 'source_event_key', 'payload_hash', 'turn_id', 'deadline_at', 'max_attempts');

-- 0002_durable_refs.sql
-- Durable refs for the first read vertical. Dated SDK EventStore remains the
-- authoritative Action stream; action_ref is an opaque binding, not a new journal.
-- Publisher/knowledge/evaluation/scheduler tables are deliberately deferred.

CREATE TABLE payload_refs (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    content_hash text NOT NULL CHECK (content_hash ~ '^[0-9a-f]{64}$'),
    encrypted_ref text,
    encryption_key_ref text,
    classification text NOT NULL,
    purpose text NOT NULL,
    retention_until timestamptz NOT NULL,
    purged_at timestamptz,
    CHECK ((purged_at IS NULL AND encrypted_ref IS NOT NULL AND encryption_key_ref IS NOT NULL) OR (purged_at IS NOT NULL AND encrypted_ref IS NULL AND encryption_key_ref IS NULL))
);

CREATE TRIGGER version_guard BEFORE UPDATE ON payload_refs FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON payload_refs FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('content_hash', 'classification', 'purpose', 'retention_until');

CREATE TABLE invocation_intents (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    run_id text NOT NULL,
    step_key text NOT NULL,
    invocation_key text NOT NULL,
    request_hash text NOT NULL CHECK (request_hash ~ '^[0-9a-f]{64}$'),
    request_ref text NOT NULL,
    model_ref text NOT NULL,
    admission_ref text NOT NULL,
    UNIQUE (tenant_id, run_id, invocation_key),
    UNIQUE (tenant_id, id, run_id),
    FOREIGN KEY (tenant_id, run_id, step_key) REFERENCES run_steps(tenant_id, run_id, step_key) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON invocation_intents FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON invocation_intents FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('run_id', 'step_key', 'invocation_key', 'request_hash', 'request_ref', 'model_ref', 'admission_ref');

CREATE TABLE invocation_results (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    invocation_id text NOT NULL,
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    outcome text NOT NULL CHECK (outcome IN ('success','failed','unknown')),
    result_ref text,
    UNIQUE (tenant_id, invocation_id),
    FOREIGN KEY (tenant_id, invocation_id) REFERENCES invocation_intents(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON invocation_results FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON invocation_results FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('invocation_id', 'payload_hash', 'outcome', 'result_ref');

CREATE TABLE proposal_map (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    run_id text NOT NULL,
    invocation_id text NOT NULL,
    proposal_key text NOT NULL,
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    proposal_ref text NOT NULL,
    action_ref text NOT NULL,
    UNIQUE (tenant_id, run_id, invocation_id, proposal_key),
    UNIQUE (tenant_id, action_ref),
    FOREIGN KEY (tenant_id, invocation_id, run_id) REFERENCES invocation_intents(tenant_id, id, run_id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON proposal_map FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON proposal_map FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('run_id', 'invocation_id', 'proposal_key', 'payload_hash', 'proposal_ref', 'action_ref');

CREATE TABLE effect_intents (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    action_ref text NOT NULL,
    effect_key text NOT NULL,
    owner_namespace text NOT NULL,
    owner_operation_key text NOT NULL,
    request_hash text NOT NULL CHECK (request_hash ~ '^[0-9a-f]{64}$'),
    request_ref text NOT NULL,
    outcome text NOT NULL DEFAULT 'pending' CHECK (outcome IN ('pending','success','failed','unknown')),
    receipt_ref text,
    UNIQUE (tenant_id, action_ref, effect_key),
    UNIQUE (tenant_id, owner_namespace, owner_operation_key),
    FOREIGN KEY (tenant_id, action_ref) REFERENCES proposal_map(tenant_id, action_ref) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON effect_intents FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON effect_intents FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('action_ref', 'effect_key', 'owner_namespace', 'owner_operation_key', 'request_hash', 'request_ref');

CREATE TABLE responses (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    run_id text NOT NULL,
    response_key text NOT NULL,
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    payload_ref_id text NOT NULL,
    UNIQUE (tenant_id, run_id, response_key),
    UNIQUE (tenant_id, id, run_id),
    FOREIGN KEY (tenant_id, run_id) REFERENCES runs(tenant_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (tenant_id, payload_ref_id) REFERENCES payload_refs(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON responses FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON responses FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('run_id', 'response_key', 'payload_hash', 'payload_ref_id');

CREATE TABLE delivery_intents (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    run_id text NOT NULL,
    response_id text NOT NULL,
    destination text NOT NULL,
    delivery_key text NOT NULL,
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    outcome text NOT NULL DEFAULT 'pending' CHECK (outcome IN ('pending','success','failed','unknown')),
    receipt_ref text,
    UNIQUE (tenant_id, run_id, response_id, destination),
    UNIQUE (tenant_id, delivery_key),
    FOREIGN KEY (tenant_id, response_id, run_id) REFERENCES responses(tenant_id, id, run_id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON delivery_intents FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON delivery_intents FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('run_id', 'response_id', 'destination', 'delivery_key', 'payload_hash');

CREATE TABLE delivery_receipts (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    delivery_id text NOT NULL,
    receipt_version bigint NOT NULL CHECK (receipt_version >= 0),
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    outcome text NOT NULL CHECK (outcome IN ('success','failed','unknown')),
    receipt_ref text,
    UNIQUE (tenant_id, delivery_id, receipt_version),
    FOREIGN KEY (tenant_id, delivery_id) REFERENCES delivery_intents(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON delivery_receipts FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON delivery_receipts FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('delivery_id', 'receipt_version', 'payload_hash', 'outcome', 'receipt_ref');

CREATE TABLE usage_versions (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    invocation_id text NOT NULL,
    usage_version bigint NOT NULL CHECK (usage_version >= 0),
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    input_tokens bigint CHECK (input_tokens >= 0),
    output_tokens bigint CHECK (output_tokens >= 0),
    owner_fact_ref text,
    UNIQUE (tenant_id, invocation_id, usage_version),
    FOREIGN KEY (tenant_id, invocation_id) REFERENCES invocation_intents(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON usage_versions FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON usage_versions FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('invocation_id', 'usage_version', 'payload_hash', 'input_tokens', 'output_tokens', 'owner_fact_ref');

CREATE TABLE outbox (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id, id),
    event_key text NOT NULL,
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    event_type text NOT NULL,
    aggregate_ref text NOT NULL,
    payload_ref_id text,
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','dispatched','deadletter','unknown')),
    available_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    deadline_at timestamptz NOT NULL,
    attempt_count integer NOT NULL DEFAULT 0 CHECK (attempt_count >= 0),
    max_attempts integer NOT NULL DEFAULT 8 CHECK (max_attempts > 0),
    claim_owner text,
    claimed_until timestamptz,
    fencing_epoch bigint NOT NULL DEFAULT 0 CHECK (fencing_epoch >= 0),
    dispatched_at timestamptz,
    retention_until timestamptz NOT NULL,
    UNIQUE (tenant_id, event_key),
    CHECK ((claim_owner IS NULL) = (claimed_until IS NULL)),
    CHECK (attempt_count <= max_attempts),
    CHECK ((status = 'dispatched') = (dispatched_at IS NOT NULL)),
    CHECK (deadline_at >= created_at AND retention_until >= deadline_at),
    FOREIGN KEY (tenant_id, payload_ref_id) REFERENCES payload_refs(tenant_id, id) ON DELETE RESTRICT
);

CREATE TRIGGER version_guard BEFORE UPDATE ON outbox FOR EACH ROW EXECUTE FUNCTION platform_version_guard();

CREATE TRIGGER identity_guard BEFORE UPDATE ON outbox FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('event_key', 'payload_hash', 'event_type', 'aggregate_ref', 'payload_ref_id', 'deadline_at', 'retention_until', 'max_attempts');

-- Scan only terminal, resolved transport receipts for retention. Pending/unknown
-- work and their payload refs cannot be removed by a retention candidate query.
CREATE VIEW outbox_retention_candidates AS
    SELECT tenant_id, id FROM outbox
    WHERE status = 'dispatched' AND retention_until < clock_timestamp();
CREATE FUNCTION platform_outbox_delete_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF OLD.status <> 'dispatched' OR OLD.retention_until >= clock_timestamp() THEN
        RAISE EXCEPTION 'unresolved or retained outbox' USING ERRCODE = '23514';
    END IF;
    RETURN OLD;
END $$;
CREATE TRIGGER retention_guard BEFORE DELETE ON outbox FOR EACH ROW EXECUTE FUNCTION platform_outbox_delete_guard();
CREATE FUNCTION platform_payload_purge_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF OLD.purged_at IS NOT NULL OR OLD.retention_until > clock_timestamp()
       OR EXISTS (SELECT 1 FROM outbox WHERE tenant_id = OLD.tenant_id AND payload_ref_id = OLD.id AND status <> 'dispatched') THEN
        RAISE EXCEPTION 'payload retention or unresolved work' USING ERRCODE = '23514';
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'preserve payload tombstone' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER retention_guard BEFORE UPDATE OF encrypted_ref, encryption_key_ref, purged_at OR DELETE ON payload_refs
    FOR EACH ROW EXECUTE FUNCTION platform_payload_purge_guard();
CREATE INDEX outbox_ready ON outbox(tenant_id, available_at, id) WHERE status = 'pending';
CREATE INDEX inbox_ready ON inbox(tenant_id, available_at, id) WHERE status = 'pending';
CREATE INDEX inbox_claim_expiry ON inbox(tenant_id, claimed_until) WHERE claim_owner IS NOT NULL;
CREATE INDEX outbox_claim_expiry ON outbox(tenant_id, claimed_until) WHERE claim_owner IS NOT NULL;
CREATE INDEX outbox_retention ON outbox(tenant_id, retention_until) WHERE status = 'dispatched';
CREATE INDEX runs_lease_expiry ON runs(tenant_id, lease_until) WHERE claim_owner IS NOT NULL;
CREATE INDEX effect_intents_unresolved ON effect_intents(tenant_id, outcome) WHERE outcome IN ('pending','unknown');
CREATE INDEX delivery_intents_unresolved ON delivery_intents(tenant_id, outcome) WHERE outcome IN ('pending','unknown');
CREATE INDEX payload_refs_retention ON payload_refs(tenant_id, retention_until) WHERE purged_at IS NULL;

CREATE INDEX sessions_parent ON sessions(tenant_id, instance_id);

CREATE INDEX turns_parent ON turns(tenant_id, session_id);

CREATE INDEX runs_parent ON runs(tenant_id, turn_id);

CREATE INDEX run_steps_parent ON run_steps(tenant_id, run_id);

CREATE INDEX inbox_parent ON inbox(tenant_id, turn_id);

CREATE INDEX invocation_intents_parent ON invocation_intents(tenant_id, run_id, step_key);

CREATE INDEX invocation_results_parent ON invocation_results(tenant_id, invocation_id);

CREATE INDEX proposal_map_parent ON proposal_map(tenant_id, invocation_id, run_id);

CREATE INDEX effect_intents_parent ON effect_intents(tenant_id, action_ref);

CREATE INDEX responses_parent ON responses(tenant_id, run_id);

CREATE INDEX delivery_intents_parent ON delivery_intents(tenant_id, response_id, run_id);

CREATE INDEX delivery_receipts_parent ON delivery_receipts(tenant_id, delivery_id);

CREATE INDEX usage_versions_parent ON usage_versions(tenant_id, invocation_id);

CREATE INDEX outbox_parent ON outbox(tenant_id, payload_ref_id);

CREATE INDEX responses_payload ON responses(tenant_id, payload_ref_id);

-- Results and identity mappings are append-only evidence; corrections use a new
-- invocation/usage/receipt version rather than overwriting an accepted record.
CREATE FUNCTION platform_append_only_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    RAISE EXCEPTION 'append-only evidence' USING ERRCODE = '23505';
END $$;
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON invocation_results
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON proposal_map
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON usage_versions
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON delivery_receipts
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();

-- 0003_action_journal.sql
-- The dated EventStore remains the only Action journal. IDs below are storage
-- aliases, not a new wire format; ts_text preserves the exact hashed timestamp.
CREATE TABLE agentools_event_streams (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    action_id text NOT NULL CHECK (action_id <> ''),
    id text GENERATED ALWAYS AS (action_id) STORED NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    current_seq bigint NOT NULL DEFAULT 0 CHECK (current_seq >= 0),
    PRIMARY KEY (tenant_id,id),
    UNIQUE (tenant_id,action_id),
    FOREIGN KEY (tenant_id,action_id) REFERENCES proposal_map(tenant_id,action_ref) ON DELETE RESTRICT
);
CREATE FUNCTION platform_stream_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id OR NEW.action_id IS DISTINCT FROM OLD.action_id
       OR NEW.created_at IS DISTINCT FROM OLD.created_at OR NEW.current_seq <= OLD.current_seq THEN
        RAISE EXCEPTION 'immutable stream or non-increasing sequence' USING ERRCODE = '23514';
    END IF;
    NEW.version := OLD.version+1;
    NEW.updated_at := clock_timestamp();
    RETURN NEW;
END $$;
CREATE TRIGGER stream_guard BEFORE UPDATE ON agentools_event_streams FOR EACH ROW EXECUTE FUNCTION platform_stream_guard();

CREATE TABLE agentools_events (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    event_id text NOT NULL CHECK (event_id <> ''),
    id text GENERATED ALWAYS AS (event_id) STORED NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    action_id text NOT NULL,
    seq bigint NOT NULL CHECK (seq >= 1),
    expected_prev_seq bigint NOT NULL CHECK (expected_prev_seq=seq-1),
    kind text NOT NULL,
    event_version integer NOT NULL CHECK (event_version >= 1),
    spec_rev text NOT NULL,
    actor_type text NOT NULL,
    actor_id text NOT NULL,
    ts timestamptz NOT NULL,
    ts_text text NOT NULL,
    payload_json text NOT NULL CHECK ((jsonb_typeof(payload_json::jsonb) = 'object' OR payload_json::jsonb='[]'::jsonb) AND octet_length(payload_json) <= 16384),
    epoch bigint CHECK (epoch >= 1),
    prev_hash text CHECK (prev_hash ~ '^sha-256:[0-9a-f]{64}$'),
    content_hash text NOT NULL CHECK (content_hash ~ '^sha-256:[0-9a-f]{64}$'),
    global_position bigint GENERATED ALWAYS AS IDENTITY,
    PRIMARY KEY (tenant_id,id),
    UNIQUE (tenant_id,event_id),
    UNIQUE (tenant_id,action_id,seq),
    UNIQUE (global_position),
    FOREIGN KEY (tenant_id,action_id) REFERENCES agentools_event_streams(tenant_id,action_id) ON DELETE RESTRICT
);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON agentools_events FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();

CREATE TABLE action_current (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    state jsonb NOT NULL CHECK (jsonb_typeof(state)='object'),
    digest text NOT NULL CHECK (digest ~ '^sha-256:[0-9a-f]{64}$'),
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,id) REFERENCES agentools_event_streams(tenant_id,action_id) ON DELETE RESTRICT
);
CREATE FUNCTION platform_projection_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF TG_OP='UPDATE' THEN
        IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id OR NEW.id IS DISTINCT FROM OLD.id
           OR NEW.created_at IS DISTINCT FROM OLD.created_at OR NEW.version <= OLD.version THEN
            RAISE EXCEPTION 'projection needs a new journal version' USING ERRCODE = '23514';
        END IF;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM agentools_event_streams s WHERE s.tenant_id=NEW.tenant_id
        AND s.action_id=NEW.id AND s.current_seq=NEW.version)
       OR (NEW.state->>'seq')::bigint IS DISTINCT FROM NEW.version THEN
        RAISE EXCEPTION 'projection must match journal head' USING ERRCODE = '23514';
    END IF;
    NEW.updated_at := clock_timestamp();
    RETURN NEW;
END $$;
CREATE TRIGGER projection_guard BEFORE INSERT OR UPDATE ON action_current FOR EACH ROW EXECUTE FUNCTION platform_projection_guard();

CREATE TABLE action_projection_rebuilds (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    action_id text NOT NULL,
    state jsonb NOT NULL CHECK (jsonb_typeof(state)='object'),
    digest text NOT NULL CHECK (digest ~ '^sha-256:[0-9a-f]{64}$'),
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,action_id) REFERENCES agentools_event_streams(tenant_id,action_id) ON DELETE RESTRICT
);
CREATE INDEX action_projection_rebuilds_parent ON action_projection_rebuilds(tenant_id,action_id);
ALTER TABLE effect_intents ADD COLUMN request_context jsonb CHECK
    (jsonb_typeof(request_context)='object' AND octet_length(request_context::text) <= 16384);
ALTER TABLE effect_intents ADD COLUMN claim_epoch bigint CHECK (claim_epoch >= 1);
ALTER TABLE effect_intents ADD CONSTRAINT effect_context_pair CHECK ((request_context IS NULL)=(claim_epoch IS NULL));
CREATE TRIGGER request_identity BEFORE UPDATE ON effect_intents FOR EACH ROW
    EXECUTE FUNCTION platform_identity_guard('request_context','claim_epoch');

-- A direct journal append cannot commit a partial platform transaction. The
-- repository additionally validates the canonical reducer/digest before writing.
CREATE FUNCTION platform_action_commit_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
DECLARE head bigint; last_event text;
BEGIN
    SELECT current_seq INTO head FROM agentools_event_streams WHERE tenant_id=NEW.tenant_id AND action_id=NEW.action_id;
    SELECT event_id INTO last_event FROM agentools_events WHERE tenant_id=NEW.tenant_id AND action_id=NEW.action_id AND seq=head;
    IF NOT EXISTS (SELECT 1 FROM action_current WHERE tenant_id=NEW.tenant_id AND id=NEW.action_id AND version=head)
       OR NOT EXISTS (SELECT 1 FROM outbox WHERE tenant_id=NEW.tenant_id AND event_key='action.event:' || last_event) THEN
        RAISE EXCEPTION 'journal projection outbox must commit together' USING ERRCODE = '23514';
    END IF;
    IF EXISTS (SELECT 1 FROM agentools_events e WHERE e.tenant_id=NEW.tenant_id AND e.action_id=NEW.action_id
        AND e.kind='effect_requested' AND NOT EXISTS (SELECT 1 FROM effect_intents i
            WHERE i.tenant_id=e.tenant_id AND i.action_ref=e.action_id AND i.effect_key=e.payload_json::jsonb->>'effect_id'
            AND i.request_hash=e.payload_json::jsonb->>'request_hash' AND i.request_ref=e.payload_json::jsonb->>'request_ref'
            AND i.owner_operation_key=e.payload_json::jsonb->>'idempotency_key' AND i.claim_epoch=e.epoch
            AND i.request_context IS NOT NULL)) THEN
        RAISE EXCEPTION 'committed immutable effect intent required' USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER action_commit_guard AFTER INSERT OR UPDATE ON agentools_event_streams
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION platform_action_commit_guard();

-- 0004_payload_lifecycle.sql
-- Payload bytes stay in the encrypted owner store. These are technical handles,
-- per-session authority bindings, dependent materializations and minimal audit.
ALTER TABLE payload_refs ADD COLUMN session_id text;
ALTER TABLE payload_refs ADD COLUMN binding_hash text CHECK (binding_hash ~ '^[0-9a-f]{64}$');
ALTER TABLE payload_refs ADD COLUMN purge_pending_at timestamptz;
ALTER TABLE payload_refs ADD COLUMN purge_token text CHECK (purge_token ~ '^[0-9a-f]{64}$');
ALTER TABLE payload_refs ADD CONSTRAINT payload_session_fk FOREIGN KEY (tenant_id,session_id) REFERENCES sessions(tenant_id,id) ON DELETE RESTRICT;
ALTER TABLE payload_refs ADD CONSTRAINT payload_binding_pair CHECK ((session_id IS NULL)=(binding_hash IS NULL));
ALTER TABLE payload_refs ADD CONSTRAINT payload_pending_pair CHECK ((purge_pending_at IS NULL)=(purge_token IS NULL));
CREATE INDEX payload_refs_session ON payload_refs(tenant_id,session_id);
CREATE TRIGGER binding_identity BEFORE UPDATE ON payload_refs FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('session_id','binding_hash');

CREATE TABLE payload_materializations (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    payload_id text NOT NULL,
    binding_hash text NOT NULL CHECK (binding_hash ~ '^[0-9a-f]{64}$'),
    encrypted_ref text,
    encryption_key_ref text,
    purged_at timestamptz,
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,payload_id) REFERENCES payload_refs(tenant_id,id) ON DELETE RESTRICT,
    CHECK ((purged_at IS NULL AND encrypted_ref IS NOT NULL AND encryption_key_ref IS NOT NULL)
        OR (purged_at IS NOT NULL AND encrypted_ref IS NULL AND encryption_key_ref IS NULL))
);
CREATE INDEX payload_materializations_parent ON payload_materializations(tenant_id,payload_id);
CREATE TRIGGER version_guard BEFORE UPDATE ON payload_materializations FOR EACH ROW EXECUTE FUNCTION platform_version_guard();
CREATE TRIGGER identity_guard BEFORE UPDATE ON payload_materializations FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('payload_id','binding_hash');

CREATE TABLE payload_access_audit (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    payload_id text NOT NULL,
    actor_ref text NOT NULL,
    purpose text NOT NULL,
    operation text NOT NULL CHECK (operation IN ('register','status','materialize','dereference','purge')),
    outcome text NOT NULL CHECK (outcome IN ('authorized','released','denied','unknown','purged','integrity_conflict')),
    decision_ref text,
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,payload_id) REFERENCES payload_refs(tenant_id,id) ON DELETE RESTRICT
);
CREATE INDEX payload_access_audit_parent ON payload_access_audit(tenant_id,payload_id);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON payload_access_audit FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();

CREATE FUNCTION platform_payload_unresolved(tenant text, payload text) RETURNS boolean LANGUAGE sql STABLE SET search_path = pg_catalog, ai_agt, pg_temp AS $$
    SELECT EXISTS (SELECT 1 FROM outbox WHERE tenant_id=tenant AND payload_ref_id=payload AND status<>'dispatched')
    OR EXISTS (SELECT 1 FROM delivery_intents d JOIN responses r ON r.tenant_id=d.tenant_id AND r.id=d.response_id
        WHERE r.tenant_id=tenant AND r.payload_ref_id=payload AND d.outcome IN ('pending','unknown'))
    OR EXISTS (SELECT 1 FROM effect_intents WHERE tenant_id=tenant AND request_ref=payload AND outcome IN ('pending','unknown'))
    OR EXISTS (SELECT 1 FROM invocation_intents i LEFT JOIN invocation_results x ON x.tenant_id=i.tenant_id AND x.invocation_id=i.id
        WHERE i.tenant_id=tenant AND i.request_ref=payload AND (x.outcome IS NULL OR x.outcome='unknown'))
    OR EXISTS (SELECT 1 FROM turns t JOIN runs r ON r.tenant_id=t.tenant_id AND r.turn_id=t.id
        WHERE t.tenant_id=tenant AND t.input_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM run_steps s JOIN runs r ON r.tenant_id=s.tenant_id AND r.id=s.run_id
        WHERE s.tenant_id=tenant AND s.state_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM proposal_map p JOIN runs r ON r.tenant_id=p.tenant_id AND r.id=p.run_id
        WHERE p.tenant_id=tenant AND p.proposal_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM invocation_results x JOIN invocation_intents i ON i.tenant_id=x.tenant_id AND i.id=x.invocation_id
        JOIN runs r ON r.tenant_id=i.tenant_id AND r.id=i.run_id
        WHERE x.tenant_id=tenant AND x.result_ref=payload AND r.status NOT IN ('completed','failed','cancelled'));
$$;

CREATE OR REPLACE FUNCTION platform_payload_purge_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF TG_OP='DELETE' THEN
        RAISE EXCEPTION 'preserve payload tombstone' USING ERRCODE='23514';
    END IF;
    IF OLD.purged_at IS NOT NULL OR OLD.retention_until>clock_timestamp()
       OR OLD.purge_pending_at IS NULL OR platform_payload_unresolved(OLD.tenant_id,OLD.id)
       OR NEW.encrypted_ref IS NOT NULL OR NEW.encryption_key_ref IS NOT NULL OR NEW.purged_at IS NULL THEN
        RAISE EXCEPTION 'payload retained or unresolved' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE FUNCTION platform_payload_state_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF OLD.purge_pending_at IS NOT NULL THEN
        IF NEW.purge_pending_at IS DISTINCT FROM OLD.purge_pending_at OR NEW.purge_token IS DISTINCT FROM OLD.purge_token THEN
            RAISE EXCEPTION 'immutable purge identity' USING ERRCODE='23514';
        END IF;
    ELSIF NEW.purge_pending_at IS NOT NULL THEN
        IF OLD.purged_at IS NOT NULL OR OLD.retention_until>clock_timestamp() OR platform_payload_unresolved(OLD.tenant_id,OLD.id) THEN
            RAISE EXCEPTION 'payload retained or unresolved' USING ERRCODE='23514';
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER purge_state BEFORE UPDATE ON payload_refs FOR EACH ROW EXECUTE FUNCTION platform_payload_state_guard();

-- A new unresolved reference must serialize with the purge reservation. Historical
-- refs remain as tombstone provenance; known outcome resolution stays possible.
CREATE FUNCTION platform_payload_link_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
DECLARE ref text; item record;
BEGIN
    ref := to_jsonb(NEW)->>TG_ARGV[0];
    IF ref IS NULL THEN RETURN NEW; END IF;
    IF TG_OP='UPDATE' AND TG_NARGS>1 AND (to_jsonb(NEW)->>TG_ARGV[1]) IN ('success','failed','dispatched') THEN RETURN NEW; END IF;
    SELECT purge_pending_at,purged_at INTO item FROM payload_refs WHERE tenant_id=NEW.tenant_id AND id=ref FOR UPDATE;
    IF FOUND AND (item.purge_pending_at IS NOT NULL OR item.purged_at IS NOT NULL) THEN
        RAISE EXCEPTION 'payload purge prevents new materialization' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER payload_link BEFORE INSERT OR UPDATE OF payload_ref_id,status ON outbox FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('payload_ref_id','status');
CREATE TRIGGER payload_link BEFORE INSERT OR UPDATE OF payload_ref_id ON responses FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('payload_ref_id');
CREATE TRIGGER payload_link BEFORE INSERT OR UPDATE OF request_ref,outcome ON effect_intents FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('request_ref','outcome');
CREATE TRIGGER payload_link BEFORE INSERT OR UPDATE OF request_ref ON invocation_intents FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('request_ref');
CREATE TRIGGER payload_link BEFORE INSERT OR UPDATE OF result_ref ON invocation_results FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('result_ref');
CREATE TRIGGER payload_link BEFORE INSERT OR UPDATE OF input_ref ON turns FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('input_ref');
CREATE TRIGGER payload_link BEFORE INSERT OR UPDATE OF state_ref ON run_steps FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('state_ref');
CREATE TRIGGER payload_link BEFORE INSERT OR UPDATE OF proposal_ref ON proposal_map FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('proposal_ref');
CREATE TRIGGER payload_link BEFORE INSERT ON payload_materializations FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('payload_id');

CREATE FUNCTION platform_dependent_payload_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
DECLARE ref text; item record;
BEGIN
    IF TG_TABLE_NAME='delivery_intents' THEN
        IF NEW.outcome IN ('success','failed') THEN RETURN NEW; END IF;
        SELECT payload_ref_id INTO ref FROM responses WHERE tenant_id=NEW.tenant_id AND id=NEW.response_id;
    ELSE
        IF NEW.status IN ('completed','failed','cancelled') THEN RETURN NEW; END IF;
        SELECT input_ref INTO ref FROM turns WHERE tenant_id=NEW.tenant_id AND id=NEW.turn_id;
    END IF;
    SELECT purge_pending_at,purged_at INTO item FROM payload_refs WHERE tenant_id=NEW.tenant_id AND id=ref FOR UPDATE;
    IF FOUND AND (item.purge_pending_at IS NOT NULL OR item.purged_at IS NOT NULL) THEN
        RAISE EXCEPTION 'purging payload cannot start dependent work' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER payload_dependency BEFORE INSERT OR UPDATE OF outcome,response_id ON delivery_intents FOR EACH ROW EXECUTE FUNCTION platform_dependent_payload_guard();
CREATE TRIGGER payload_dependency BEFORE INSERT OR UPDATE OF status,turn_id ON runs FOR EACH ROW EXECUTE FUNCTION platform_dependent_payload_guard();

CREATE FUNCTION platform_materialization_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'preserve materialization tombstone' USING ERRCODE='23514'; END IF;
    IF OLD.purged_at IS NOT NULL OR NEW.encrypted_ref IS NOT NULL OR NEW.encryption_key_ref IS NOT NULL OR NEW.purged_at IS NULL
       OR NOT EXISTS (SELECT 1 FROM payload_refs WHERE tenant_id=OLD.tenant_id AND id=OLD.payload_id AND purge_pending_at IS NOT NULL) THEN
        RAISE EXCEPTION 'materialization only purged with parent' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER purge_guard BEFORE UPDATE OF encrypted_ref,encryption_key_ref,purged_at OR DELETE ON payload_materializations FOR EACH ROW EXECUTE FUNCTION platform_materialization_guard();

-- 0005_delivery_resolution.sql
-- Keep historical receipts immutable. Only the latest version, bound to the
-- intent's content and owner receipt, can establish a known delivery outcome.
CREATE FUNCTION platform_delivery_resolved(tenant text, delivery text, result text, receipt text, hash text)
RETURNS boolean LANGUAGE sql STABLE SET search_path = pg_catalog, ai_agt, pg_temp AS $$
    SELECT result IN ('success','failed') AND btrim(receipt)<>'' AND EXISTS (
        SELECT 1 FROM delivery_receipts c
        WHERE c.tenant_id=tenant AND c.delivery_id=delivery
          AND c.outcome=result AND c.receipt_ref=receipt AND c.payload_hash=hash
          AND NOT EXISTS (SELECT 1 FROM delivery_receipts newer
              WHERE newer.tenant_id=c.tenant_id AND newer.delivery_id=c.delivery_id
                AND newer.receipt_version>c.receipt_version));
$$;

CREATE FUNCTION platform_delivery_resolution_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF NEW.outcome IN ('success','failed') AND (
        platform_delivery_resolved(NEW.tenant_id,NEW.id,NEW.outcome,NEW.receipt_ref,NEW.payload_hash) IS NOT TRUE
        OR NOT EXISTS (SELECT 1 FROM responses r JOIN payload_refs p ON p.tenant_id=r.tenant_id AND p.id=r.payload_ref_id
            WHERE r.tenant_id=NEW.tenant_id AND r.id=NEW.response_id
              AND r.payload_hash=NEW.payload_hash AND p.content_hash=NEW.payload_hash)) THEN
        RAISE EXCEPTION 'bound latest delivery receipt required' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER delivery_resolution BEFORE INSERT OR UPDATE OF outcome,receipt_ref ON delivery_intents
    FOR EACH ROW EXECUTE FUNCTION platform_delivery_resolution_guard();

-- A legacy intent may already say success without evidence. Check the receipt
-- head independently at reservation, at completion, and on repository retries.
CREATE OR REPLACE FUNCTION platform_payload_unresolved(tenant text, payload text) RETURNS boolean LANGUAGE sql STABLE SET search_path = pg_catalog, ai_agt, pg_temp AS $$
    SELECT EXISTS (SELECT 1 FROM outbox WHERE tenant_id=tenant AND payload_ref_id=payload AND status<>'dispatched')
    OR EXISTS (SELECT 1 FROM delivery_intents d JOIN responses r ON r.tenant_id=d.tenant_id AND r.id=d.response_id
        JOIN payload_refs p ON p.tenant_id=r.tenant_id AND p.id=r.payload_ref_id
        WHERE r.tenant_id=tenant AND r.payload_ref_id=payload AND (
            d.payload_hash<>r.payload_hash OR d.payload_hash<>p.content_hash
            OR platform_delivery_resolved(d.tenant_id,d.id,d.outcome,d.receipt_ref,d.payload_hash) IS NOT TRUE))
    OR EXISTS (SELECT 1 FROM effect_intents WHERE tenant_id=tenant AND request_ref=payload AND outcome IN ('pending','unknown'))
    OR EXISTS (SELECT 1 FROM invocation_intents i LEFT JOIN invocation_results x ON x.tenant_id=i.tenant_id AND x.invocation_id=i.id
        WHERE i.tenant_id=tenant AND i.request_ref=payload AND (x.outcome IS NULL OR x.outcome='unknown'))
    OR EXISTS (SELECT 1 FROM turns t JOIN runs r ON r.tenant_id=t.tenant_id AND r.turn_id=t.id
        WHERE t.tenant_id=tenant AND t.input_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM run_steps s JOIN runs r ON r.tenant_id=s.tenant_id AND r.id=s.run_id
        WHERE s.tenant_id=tenant AND s.state_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM proposal_map p JOIN runs r ON r.tenant_id=p.tenant_id AND r.id=p.run_id
        WHERE p.tenant_id=tenant AND p.proposal_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM invocation_results x JOIN invocation_intents i ON i.tenant_id=x.tenant_id AND i.id=x.invocation_id
        JOIN runs r ON r.tenant_id=i.tenant_id AND r.id=i.run_id
        WHERE x.tenant_id=tenant AND x.result_ref=payload AND r.status NOT IN ('completed','failed','cancelled'));
$$;

-- Receipt history can advance independently of the intent. Serialize all such
-- inserts with the payload reservation; a new unknown/mismatched head cannot
-- appear during external deletion. Replays of bound known evidence stay valid.
CREATE FUNCTION platform_delivery_receipt_payload_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
DECLARE item record;
BEGIN
    SELECT p.purge_pending_at,p.purged_at,p.content_hash,r.payload_hash AS response_hash,
        d.outcome,d.receipt_ref,d.payload_hash INTO item
        FROM delivery_intents d JOIN responses r ON r.tenant_id=d.tenant_id AND r.id=d.response_id
        JOIN payload_refs p ON p.tenant_id=r.tenant_id AND p.id=r.payload_ref_id
        WHERE d.tenant_id=NEW.tenant_id AND d.id=NEW.delivery_id FOR UPDATE OF p;
    IF FOUND AND (item.purge_pending_at IS NOT NULL OR item.purged_at IS NOT NULL) AND (
        NEW.outcome NOT IN ('success','failed') OR coalesce(btrim(NEW.receipt_ref),'')=''
        OR NEW.payload_hash<>item.payload_hash OR NEW.payload_hash<>item.response_hash OR NEW.payload_hash<>item.content_hash
        OR (platform_delivery_resolved(NEW.tenant_id,NEW.delivery_id,item.outcome,item.receipt_ref,item.payload_hash) IS TRUE
            AND (NEW.outcome IS DISTINCT FROM item.outcome OR NEW.receipt_ref IS DISTINCT FROM item.receipt_ref))) THEN
        RAISE EXCEPTION 'payload purge prevents unresolved delivery receipt' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER payload_dependency BEFORE INSERT ON delivery_receipts
    FOR EACH ROW EXECUTE FUNCTION platform_delivery_receipt_payload_guard();

-- 0006_delivery_claims.sql
-- Delivery owner coordination only: no transcript bytes and no provider/model loop.
CREATE TABLE source_fences (
    tenant_id text NOT NULL CHECK (tenant_id<>''),
    id text NOT NULL CHECK (id<>''),
    version bigint NOT NULL DEFAULT 0 CHECK (version>=0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    watermark bigint NOT NULL CHECK (watermark > 0),
    closed boolean NOT NULL DEFAULT false,
    PRIMARY KEY (tenant_id,id)
);
CREATE TRIGGER version_guard BEFORE UPDATE ON source_fences FOR EACH ROW EXECUTE FUNCTION platform_version_guard();
CREATE FUNCTION platform_source_closed_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF NEW.watermark<OLD.watermark OR (OLD.closed AND NOT NEW.closed) THEN
        RAISE EXCEPTION 'source closure is monotonic' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER closure_guard BEFORE UPDATE ON source_fences FOR EACH ROW EXECUTE FUNCTION platform_source_closed_guard();

CREATE TABLE delivery_controls (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version>=0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    session_id text NOT NULL,
    source_ref text NOT NULL,
    source_revision bigint NOT NULL CHECK (source_revision>0),
    response_version bigint NOT NULL CHECK (response_version>0),
    policy_revision text NOT NULL,
    display_hash text NOT NULL CHECK (display_hash ~ '^[0-9a-f]{64}$'),
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','sending','delivered','unknown','failed','cancelled')),
    cancelled boolean NOT NULL DEFAULT false,
    claim_owner text,
    lease_until timestamptz,
    fencing_epoch bigint NOT NULL DEFAULT 0 CHECK (fencing_epoch>=0),
    attempt_count integer NOT NULL DEFAULT 0 CHECK (attempt_count>=0),
    max_attempts integer NOT NULL DEFAULT 12 CHECK (max_attempts BETWEEN 1 AND 100),
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,id) REFERENCES delivery_intents(tenant_id,id) ON DELETE RESTRICT,
    FOREIGN KEY (tenant_id,session_id) REFERENCES sessions(tenant_id,id) ON DELETE RESTRICT,
    FOREIGN KEY (tenant_id,source_ref) REFERENCES source_fences(tenant_id,id) ON DELETE RESTRICT,
    CHECK ((claim_owner IS NULL)=(lease_until IS NULL)),
    CHECK (attempt_count<=max_attempts)
);
CREATE INDEX delivery_controls_scan ON delivery_controls(tenant_id,session_id,state,lease_until,id);
CREATE INDEX delivery_controls_source ON delivery_controls(tenant_id,source_ref);
CREATE TRIGGER version_guard BEFORE UPDATE ON delivery_controls FOR EACH ROW EXECUTE FUNCTION platform_version_guard();
CREATE TRIGGER identity_guard BEFORE UPDATE ON delivery_controls FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('session_id','source_ref','source_revision','response_version','policy_revision','display_hash','max_attempts');
CREATE FUNCTION platform_delivery_control_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF OLD.cancelled AND NOT NEW.cancelled THEN
        RAISE EXCEPTION 'delivery cancellation is monotonic' USING ERRCODE='23514';
    END IF;
    IF OLD.state IN ('delivered','failed') AND NEW.state<>OLD.state THEN
        RAISE EXCEPTION 'preserve known destination fact' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER state_guard BEFORE UPDATE ON delivery_controls FOR EACH ROW EXECUTE FUNCTION platform_delivery_control_guard();

CREATE TABLE input_source_bindings (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version>=0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    session_id text NOT NULL,
    source_ref text NOT NULL,
    source_revision bigint NOT NULL CHECK (source_revision>0),
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,session_id) REFERENCES sessions(tenant_id,id) ON DELETE RESTRICT,
    FOREIGN KEY (tenant_id,source_ref) REFERENCES source_fences(tenant_id,id) ON DELETE RESTRICT
);
CREATE INDEX input_source_bindings_session ON input_source_bindings(tenant_id,session_id);
CREATE INDEX input_source_bindings_source ON input_source_bindings(tenant_id,source_ref);
CREATE INDEX turns_input_reference ON turns(tenant_id,input_ref);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON input_source_bindings FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();

CREATE TABLE source_invalidation_receipts (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version>=0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    source_ref text NOT NULL,
    watermark bigint NOT NULL CHECK (watermark>0),
    PRIMARY KEY (tenant_id,id)
);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON source_invalidation_receipts FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();

-- 0007_action_submissions.sql
-- Shared identity, not a second journal. Preserve every existing proposal binding.
CREATE TABLE action_origins (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 0 CHECK (version = 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id,id)
);
INSERT INTO action_origins(tenant_id,id) SELECT tenant_id,action_ref FROM proposal_map;
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON action_origins
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();
CREATE FUNCTION platform_proposal_action_origin() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    INSERT INTO action_origins(tenant_id,id) VALUES (NEW.tenant_id,NEW.action_ref);
    RETURN NEW;
END $$;
CREATE TRIGGER action_origin AFTER INSERT ON proposal_map
    FOR EACH ROW EXECUTE FUNCTION platform_proposal_action_origin();
ALTER TABLE agentools_event_streams DROP CONSTRAINT agentools_event_streams_tenant_id_action_id_fkey;
ALTER TABLE agentools_event_streams ADD FOREIGN KEY (tenant_id,action_id)
    REFERENCES action_origins(tenant_id,id) ON DELETE RESTRICT;
ALTER TABLE effect_intents DROP CONSTRAINT effect_intents_tenant_id_action_ref_fkey;
ALTER TABLE effect_intents ADD FOREIGN KEY (tenant_id,action_ref)
    REFERENCES action_origins(tenant_id,id) ON DELETE RESTRICT;

CREATE TABLE action_submissions (
    tenant_id text NOT NULL CHECK (tenant_id <> ''),
    id text NOT NULL CHECK (id <> ''),
    version bigint NOT NULL DEFAULT 1 CHECK (version = 1),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    submission_key text NOT NULL CHECK (submission_key <> ''),
    origin_ref text NOT NULL CHECK (origin_ref <> ''),
    proposal_id text,
    actor_ref text NOT NULL CHECK (actor_ref <> ''),
    scope_hash text NOT NULL CHECK (scope_hash ~ '^sha-256:[0-9a-f]{64}$'),
    request_hash text NOT NULL CHECK (request_hash ~ '^sha-256:[0-9a-f]{64}$'),
    definition_ref jsonb NOT NULL CHECK (jsonb_typeof(definition_ref)='object'),
    input_ref text NOT NULL CHECK (input_ref <> ''),
    input_hash text NOT NULL CHECK (input_hash ~ '^sha-256:[0-9a-f]{64}$'),
    deadline_at timestamptz NOT NULL,
    PRIMARY KEY (tenant_id,id),
    UNIQUE (tenant_id,submission_key),
    UNIQUE (tenant_id,proposal_id),
    FOREIGN KEY (tenant_id,id) REFERENCES action_origins(tenant_id,id) ON DELETE RESTRICT,
    FOREIGN KEY (tenant_id,proposal_id) REFERENCES proposal_map(tenant_id,id) ON DELETE RESTRICT
);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON action_submissions
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();
CREATE FUNCTION platform_action_origin_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM proposal_map WHERE tenant_id=NEW.tenant_id AND action_ref=NEW.id)
       AND NOT EXISTS (SELECT 1 FROM action_submissions WHERE tenant_id=NEW.tenant_id AND id=NEW.id) THEN
        RAISE EXCEPTION 'action requires a durable origin' USING ERRCODE='23514';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER origin_commit_guard AFTER INSERT ON action_origins
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION platform_action_origin_guard();
CREATE FUNCTION platform_submission_commit_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM agentools_events WHERE tenant_id=NEW.tenant_id AND action_id=NEW.id
        AND seq=1 AND kind='action_created')
       OR NOT EXISTS (SELECT 1 FROM action_current WHERE tenant_id=NEW.tenant_id AND id=NEW.id)
       OR (NEW.proposal_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM proposal_map
           WHERE tenant_id=NEW.tenant_id AND id=NEW.proposal_id AND action_ref=NEW.id
             AND payload_hash=substring(NEW.input_hash from 9))) THEN
        RAISE EXCEPTION 'submission requires committed dated action and matching proposal' USING ERRCODE='23514';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER submission_commit_guard AFTER INSERT ON action_submissions
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION platform_submission_commit_guard();

-- 0008_payload_holds.sql
-- A hold is durable owner evidence. Release never deletes its identity or permits
-- that identity to become active again. All hold/purge races lock the parent.
CREATE TABLE payload_holds (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    payload_id text NOT NULL,
    authority_ref text NOT NULL CHECK (btrim(authority_ref) <> ''),
    released_by text,
    released_at timestamptz,
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,payload_id) REFERENCES payload_refs(tenant_id,id) ON DELETE RESTRICT,
    CHECK ((released_at IS NULL) = (released_by IS NULL))
);
CREATE INDEX payload_holds_parent ON payload_holds(tenant_id,payload_id);
CREATE TRIGGER version_guard BEFORE UPDATE ON payload_holds FOR EACH ROW EXECUTE FUNCTION platform_version_guard();
CREATE TRIGGER identity_guard BEFORE UPDATE ON payload_holds FOR EACH ROW EXECUTE FUNCTION platform_identity_guard('payload_id','authority_ref');

CREATE FUNCTION platform_payload_hold_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
DECLARE item record;
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'preserve hold receipt' USING ERRCODE='23514'; END IF;
    SELECT purge_pending_at,purged_at INTO item FROM payload_refs
        WHERE tenant_id=NEW.tenant_id AND id=NEW.payload_id FOR UPDATE;
    IF TG_OP='INSERT' THEN
        IF NOT FOUND OR item.purge_pending_at IS NOT NULL OR item.purged_at IS NOT NULL
           OR NEW.released_at IS NOT NULL THEN
            RAISE EXCEPTION 'hold cannot resurrect purging payload' USING ERRCODE='23514';
        END IF;
    ELSIF OLD.released_at IS NOT NULL OR NEW.released_at IS NULL OR btrim(NEW.released_by)='' THEN
        RAISE EXCEPTION 'hold release is monotonic' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER hold_state BEFORE INSERT OR UPDATE OR DELETE ON payload_holds
    FOR EACH ROW EXECUTE FUNCTION platform_payload_hold_guard();

CREATE FUNCTION platform_payload_retention_hold_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF (NEW.purge_pending_at IS DISTINCT FROM OLD.purge_pending_at OR NEW.purged_at IS DISTINCT FROM OLD.purged_at)
       AND EXISTS (SELECT 1 FROM payload_holds WHERE tenant_id=OLD.tenant_id AND payload_id=OLD.id AND released_at IS NULL) THEN
        RAISE EXCEPTION 'active payload hold' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER retention_hold BEFORE UPDATE OF purge_pending_at,purged_at ON payload_refs
    FOR EACH ROW EXECUTE FUNCTION platform_payload_retention_hold_guard();

-- PLAN2 now admits direct Action submissions too. An Action acceptance/terminal
-- label alone is not a qualified payload-release receipt; retain these links
-- until that owner supplies its exact resolution contract. Keep all v5 guards.
CREATE OR REPLACE FUNCTION platform_payload_unresolved(tenant text, payload text) RETURNS boolean LANGUAGE sql STABLE SET search_path = pg_catalog, ai_agt, pg_temp AS $$
    SELECT EXISTS (SELECT 1 FROM outbox WHERE tenant_id=tenant AND payload_ref_id=payload AND status<>'dispatched')
    OR EXISTS (SELECT 1 FROM delivery_intents d JOIN responses r ON r.tenant_id=d.tenant_id AND r.id=d.response_id
        JOIN payload_refs p ON p.tenant_id=r.tenant_id AND p.id=r.payload_ref_id
        WHERE r.tenant_id=tenant AND r.payload_ref_id=payload AND (
            d.payload_hash<>r.payload_hash OR d.payload_hash<>p.content_hash
            OR platform_delivery_resolved(d.tenant_id,d.id,d.outcome,d.receipt_ref,d.payload_hash) IS NOT TRUE))
    OR EXISTS (SELECT 1 FROM effect_intents WHERE tenant_id=tenant AND request_ref=payload AND outcome IN ('pending','unknown'))
    OR EXISTS (SELECT 1 FROM invocation_intents i LEFT JOIN invocation_results x ON x.tenant_id=i.tenant_id AND x.invocation_id=i.id
        WHERE i.tenant_id=tenant AND i.request_ref=payload AND (x.outcome IS NULL OR x.outcome='unknown'))
    OR EXISTS (SELECT 1 FROM turns t JOIN runs r ON r.tenant_id=t.tenant_id AND r.turn_id=t.id
        WHERE t.tenant_id=tenant AND t.input_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM run_steps s JOIN runs r ON r.tenant_id=s.tenant_id AND r.id=s.run_id
        WHERE s.tenant_id=tenant AND s.state_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM proposal_map p JOIN runs r ON r.tenant_id=p.tenant_id AND r.id=p.run_id
        WHERE p.tenant_id=tenant AND p.proposal_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM invocation_results x JOIN invocation_intents i ON i.tenant_id=x.tenant_id AND i.id=x.invocation_id
        JOIN runs r ON r.tenant_id=i.tenant_id AND r.id=i.run_id
        WHERE x.tenant_id=tenant AND x.result_ref=payload AND r.status NOT IN ('completed','failed','cancelled'))
    OR EXISTS (SELECT 1 FROM action_submissions WHERE tenant_id=tenant AND input_ref=payload);
$$;

CREATE TRIGGER payload_link BEFORE INSERT ON action_submissions
    FOR EACH ROW EXECUTE FUNCTION platform_payload_link_guard('input_ref');

-- 0009_confirmation.sql
-- at1 stays unchanged. Only encrypted preview/token bytes and technical bindings live here.
CREATE TABLE confirmation_previews (
    tenant_id text NOT NULL, id text NOT NULL,
    version bigint NOT NULL DEFAULT 1 CHECK (version=1),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    action_ref text NOT NULL, request_hash text NOT NULL CHECK (request_hash ~ '^sha-256:[0-9a-f]{64}$'),
    binding_hash text NOT NULL CHECK (binding_hash ~ '^sha-256:[0-9a-f]{64}$'), binding jsonb NOT NULL,
    token_digest text NOT NULL CHECK (token_digest ~ '^sha-256:[0-9a-f]{64}$'), sealed text NOT NULL,
    PRIMARY KEY (tenant_id,id), UNIQUE (tenant_id,action_ref), UNIQUE (tenant_id,token_digest),
    FOREIGN KEY (tenant_id,action_ref) REFERENCES action_origins(tenant_id,id)
);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON confirmation_previews FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();
CREATE TABLE confirmation_proofs (
    tenant_id text NOT NULL, id text NOT NULL,
    version bigint NOT NULL DEFAULT 1 CHECK (version=1),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    source_ref text NOT NULL, source_hash text NOT NULL, binding_hash text NOT NULL,
    actor_ref text NOT NULL, channel text NOT NULL CHECK (channel IN ('ui','voice')),
    expires_at timestamptz NOT NULL, journal_version bigint NOT NULL,
    PRIMARY KEY (tenant_id,id), UNIQUE (tenant_id,source_ref),
    FOREIGN KEY (tenant_id,id) REFERENCES confirmation_previews(tenant_id,id)
);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON confirmation_proofs FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();
CREATE FUNCTION platform_confirmation_commit_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF TG_TABLE_NAME='confirmation_previews' THEN
        IF NOT EXISTS (SELECT 1 FROM agentools_events WHERE tenant_id=NEW.tenant_id AND action_id=NEW.action_ref
            AND seq=(NEW.binding->>'action_version')::bigint AND kind='confirmation_requested'
            AND payload_json::jsonb->>'proposal_id'=NEW.id AND payload_json::jsonb->>'binding_hash'=NEW.binding_hash) THEN
            RAISE EXCEPTION 'preview requires a committed journal binding' USING ERRCODE='23514';
        END IF;
    ELSE
        IF NOT EXISTS (SELECT 1 FROM confirmation_previews p JOIN agentools_events e
            ON e.tenant_id=p.tenant_id AND e.action_id=p.action_ref
            WHERE p.tenant_id=NEW.tenant_id AND p.id=NEW.id AND p.binding_hash=NEW.binding_hash
            AND NEW.expires_at<=(p.binding->>'expires_at')::timestamptz
            AND e.seq=NEW.journal_version AND e.kind='platform.confirmation.proof'
            AND e.payload_json::jsonb->>'proposal_id'=NEW.id AND e.payload_json::jsonb->>'binding_hash'=NEW.binding_hash
            AND e.payload_json::jsonb->>'source_ref'=NEW.source_ref AND e.payload_json::jsonb->>'source_hash'=NEW.source_hash
            AND e.payload_json::jsonb->>'actor_ref'=NEW.actor_ref AND e.payload_json::jsonb->>'channel'=NEW.channel) THEN
            RAISE EXCEPTION 'proof requires authenticated journal evidence' USING ERRCODE='23514';
        END IF;
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER preview_commit AFTER INSERT ON confirmation_previews
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION platform_confirmation_commit_guard();
CREATE CONSTRAINT TRIGGER proof_commit AFTER INSERT ON confirmation_proofs
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION platform_confirmation_commit_guard();
-- Columns used by the existing dated PdoPostgresConfirmationTokenStore are preserved.
CREATE TABLE confirmation_consumed_tokens (
    tenant_id text NOT NULL,
    version bigint NOT NULL DEFAULT 1,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    token_id text NOT NULL, token_digest bytea NOT NULL, purpose text NOT NULL,
    outcome text NOT NULL CHECK (outcome IN ('presented','authorized','authorization_denied','policy_denied')),
    expires_at timestamptz NOT NULL, presented_at timestamptz NOT NULL,
    PRIMARY KEY (tenant_id,token_id)
);
CREATE TABLE action_cancellation_requests (
    tenant_id text NOT NULL, id text NOT NULL,
    version bigint NOT NULL DEFAULT 1 CHECK (version=1),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    action_ref text NOT NULL, request_hash text NOT NULL,
    PRIMARY KEY (tenant_id,id), FOREIGN KEY (tenant_id,action_ref) REFERENCES action_origins(tenant_id,id)
);
CREATE INDEX cancellation_action ON action_cancellation_requests(tenant_id,action_ref);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON action_cancellation_requests FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();

-- 0010_effect_recovery.sql
-- Additive technical recovery state. Domain outcome remains authoritative at the owner.
ALTER TABLE effect_intents ADD COLUMN retry_strategy text NOT NULL DEFAULT 'unsupported'
    CHECK (retry_strategy IN ('native_key','read_before_write','unsupported'));
ALTER TABLE effect_intents ADD COLUMN attempt_count integer NOT NULL DEFAULT 1 CHECK (attempt_count BETWEEN 1 AND 3);
ALTER TABLE effect_intents ADD COLUMN retry_after timestamptz NOT NULL DEFAULT clock_timestamp();
CREATE TRIGGER effect_strategy_identity BEFORE UPDATE ON effect_intents FOR EACH ROW
    EXECUTE FUNCTION platform_identity_guard('retry_strategy');

CREATE FUNCTION platform_effect_outcome_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF OLD.outcome IN ('success','failed') AND
       (NEW.outcome IS DISTINCT FROM OLD.outcome OR NEW.receipt_ref IS DISTINCT FROM OLD.receipt_ref) THEN
        RAISE EXCEPTION 'accepted effect outcome is immutable' USING ERRCODE = '23505';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER effect_outcome_guard BEFORE UPDATE ON effect_intents FOR EACH ROW
    EXECUTE FUNCTION platform_effect_outcome_guard();

-- 0011_operator_operations.sql
-- Operational audit facts, separate from Action history and domain owner ledgers.
CREATE TABLE operator_operations (
    tenant_id text NOT NULL CHECK (tenant_id<>''),
    id text NOT NULL CHECK (id<>''),
    version bigint NOT NULL DEFAULT 0 CHECK (version>=0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    kind text NOT NULL CHECK (kind IN ('run_cancel','run_finalize','action_cancel','stream_stop','tts_stop','manual_resolve','compensation_prepare')),
    target_ref text NOT NULL,
    actor_ref text NOT NULL,
    session_ref text NOT NULL,
    scope_hash text NOT NULL,
    request_hash text NOT NULL,
    expected_version bigint NOT NULL CHECK (expected_version>=0),
    expected_epoch bigint NOT NULL CHECK (expected_epoch>=0),
    reason text NOT NULL,
    evidence_ref text,
    PRIMARY KEY(tenant_id,id),
    FOREIGN KEY(tenant_id,session_ref) REFERENCES sessions(tenant_id,id) ON DELETE RESTRICT
);
CREATE INDEX operator_operations_session ON operator_operations(tenant_id,session_ref);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON operator_operations
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();

CREATE TABLE operator_operation_receipts (
    tenant_id text NOT NULL CHECK (tenant_id<>''),
    id text NOT NULL CHECK (id<>''),
    version bigint NOT NULL DEFAULT 0 CHECK (version>=0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    result_hash text NOT NULL,
    result jsonb NOT NULL CHECK (jsonb_typeof(result)='object' AND octet_length(result::text)<=4096),
    PRIMARY KEY(tenant_id,id),
    FOREIGN KEY(tenant_id,id) REFERENCES operator_operations(tenant_id,id) ON DELETE RESTRICT
);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON operator_operation_receipts
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();

CREATE FUNCTION platform_run_cancel_decision_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF NEW.status='cancelled' AND OLD.status IS DISTINCT FROM NEW.status AND NOT EXISTS (
        SELECT 1 FROM operator_operations o JOIN operator_operation_receipts r ON r.tenant_id=o.tenant_id AND r.id=o.id
        WHERE o.tenant_id=NEW.tenant_id AND o.target_ref=NEW.id AND o.kind='run_finalize' AND o.evidence_ref IS NOT NULL
          AND o.expected_version=OLD.version AND o.expected_epoch=OLD.fencing_epoch
          AND r.result->>'status'='cancelled' AND (r.result->>'version')::bigint=NEW.version
          AND (r.result->>'epoch')::bigint=NEW.fencing_epoch
    ) THEN RAISE EXCEPTION 'audited cancellation policy decision required' USING ERRCODE='23514'; END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER cancel_decision_guard AFTER UPDATE ON runs DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION platform_run_cancel_decision_guard();

-- 0012_derived_payloads.sql
-- Derived bytes use the existing encrypted payload owner and its retention,
-- holds, unresolved-work guards and physical deletion receipts. No new transcript
-- journal, delivery loop or payload column is introduced here.
CREATE TABLE derived_payloads (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL DEFAULT 0 CHECK (version>=0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    session_id text NOT NULL,
    source_ref text NOT NULL,
    source_revision bigint NOT NULL CHECK (source_revision>0),
    dependency text NOT NULL CHECK (dependency IN ('context','summary','memory-candidates','history-search','provider-cache','context-cache','temporary-payloads')),
    payload_id text NOT NULL,
    PRIMARY KEY (tenant_id,id),
    UNIQUE (tenant_id,session_id,source_ref,dependency,payload_id),
    FOREIGN KEY (tenant_id,session_id) REFERENCES sessions(tenant_id,id) ON DELETE RESTRICT,
    FOREIGN KEY (tenant_id,source_ref) REFERENCES source_fences(tenant_id,id) ON DELETE RESTRICT,
    FOREIGN KEY (tenant_id,payload_id) REFERENCES payload_refs(tenant_id,id) ON DELETE RESTRICT
);
CREATE INDEX derived_payloads_source ON derived_payloads(tenant_id,session_id,source_ref,dependency,id);
CREATE INDEX derived_payloads_fence ON derived_payloads(tenant_id,source_ref);
CREATE INDEX derived_payloads_payload ON derived_payloads(tenant_id,payload_id);
CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON derived_payloads
    FOR EACH ROW EXECUTE FUNCTION platform_append_only_guard();
CREATE FUNCTION platform_derived_link_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
DECLARE source record; payload record;
BEGIN
    SELECT closed,watermark INTO source FROM source_fences WHERE tenant_id=NEW.tenant_id AND id=NEW.source_ref FOR UPDATE;
    IF NOT FOUND OR source.closed OR source.watermark<>NEW.source_revision THEN
        RAISE EXCEPTION 'derived source closed or stale' USING ERRCODE='23514';
    END IF;
    SELECT session_id,purge_pending_at,purged_at,retention_until INTO payload FROM payload_refs
        WHERE tenant_id=NEW.tenant_id AND id=NEW.payload_id FOR UPDATE;
    IF NOT FOUND OR payload.session_id IS DISTINCT FROM NEW.session_id OR payload.purge_pending_at IS NOT NULL
        OR payload.purged_at IS NOT NULL OR payload.retention_until<=clock_timestamp() THEN
        RAISE EXCEPTION 'derived payload unavailable' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER source_guard BEFORE INSERT ON derived_payloads FOR EACH ROW EXECUTE FUNCTION platform_derived_link_guard();

CREATE TABLE derived_cleanup_receipts (
    tenant_id text NOT NULL,
    id text NOT NULL CHECK (length(id) BETWEEN 1 AND 128),
    version bigint NOT NULL DEFAULT 0 CHECK (version>=0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    session_id text NOT NULL,
    source_ref text NOT NULL,
    dependency text NOT NULL,
    watermark bigint NOT NULL CHECK (watermark>0),
    payload_hash text NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    erased_count bigint CHECK (erased_count>0),
    completed_at timestamptz,
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,session_id) REFERENCES sessions(tenant_id,id) ON DELETE RESTRICT,
    FOREIGN KEY (tenant_id,source_ref) REFERENCES source_fences(tenant_id,id) ON DELETE RESTRICT,
    CHECK ((erased_count IS NULL)=(completed_at IS NULL))
);
CREATE INDEX derived_cleanup_receipts_session ON derived_cleanup_receipts(tenant_id,session_id);
CREATE INDEX derived_cleanup_receipts_source ON derived_cleanup_receipts(tenant_id,source_ref);
CREATE TRIGGER version_guard BEFORE UPDATE ON derived_cleanup_receipts FOR EACH ROW EXECUTE FUNCTION platform_version_guard();
CREATE TRIGGER identity_guard BEFORE UPDATE ON derived_cleanup_receipts FOR EACH ROW
    EXECUTE FUNCTION platform_identity_guard('session_id','source_ref','dependency','watermark','payload_hash');
CREATE FUNCTION platform_derived_completed_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
DECLARE source record; total bigint; remaining bigint;
BEGIN
    IF TG_OP='DELETE' THEN
        RAISE EXCEPTION 'preserve derived cleanup evidence' USING ERRCODE='23514';
    END IF;
    IF TG_OP='UPDATE' AND (OLD.completed_at IS NOT NULL OR NEW.completed_at IS NULL) THEN
        RAISE EXCEPTION 'cleanup completion is monotonic' USING ERRCODE='23514';
    END IF;
    SELECT closed,watermark INTO source FROM source_fences WHERE tenant_id=NEW.tenant_id AND id=NEW.source_ref FOR UPDATE;
    IF NOT FOUND OR NOT source.closed OR source.watermark<NEW.watermark THEN
        RAISE EXCEPTION 'source cleanup not fenced' USING ERRCODE='23514';
    END IF;
    IF NEW.completed_at IS NULL THEN RETURN NEW; END IF;
    SELECT count(*),count(*) FILTER (WHERE p.purged_at IS NULL) INTO total,remaining
        FROM derived_payloads d JOIN payload_refs p ON p.tenant_id=d.tenant_id AND p.id=d.payload_id
        WHERE d.tenant_id=NEW.tenant_id AND d.session_id=NEW.session_id AND d.source_ref=NEW.source_ref AND d.dependency=NEW.dependency;
    IF total=0 OR total<>NEW.erased_count OR remaining<>0 THEN
        RAISE EXCEPTION 'physical cleanup incomplete or no registered coverage' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER completed_guard BEFORE INSERT OR UPDATE OR DELETE ON derived_cleanup_receipts FOR EACH ROW EXECUTE FUNCTION platform_derived_completed_guard();

-- 0013_confirmation_channels.sql
-- Additive confirmation_proofs.channel check matching ConfirmationChannel rules while preserving immutable 0009_confirmation.sql.
ALTER TABLE confirmation_proofs
    DROP CONSTRAINT IF EXISTS confirmation_proofs_channel_check,
    ADD CONSTRAINT confirmation_proofs_channel_check CHECK (
        channel ~ '\A[a-z][a-z0-9._:-]{0,63}\Z'
        AND channel NOT IN ('model', 'transcript', 'assistant', 'system', 'unknown')
    );

-- Budget
CREATE TABLE ai_agt.accounting_reservation (
    tenant_id text NOT NULL, id text NOT NULL, request_hash text NOT NULL, request jsonb NOT NULL,
    reservation_ref text, admission jsonb,
    status text NOT NULL CHECK (status IN ('pending','active','settling','settled','releasing','released','unknown')),
    exposure text NOT NULL DEFAULT 'unknown' CHECK (exposure IN ('not_sent','known','unknown')),
    not_sent_evidence text, version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id,id), UNIQUE (tenant_id,reservation_ref),
    CHECK (tenant_id <> '' AND id <> ''), CHECK ((exposure='not_sent')=(not_sent_evidence IS NOT NULL))
);
CREATE TABLE ai_agt.accounting_operation (
    tenant_id text NOT NULL, id text NOT NULL, admission_key text NOT NULL,
    kind text NOT NULL CHECK (kind IN ('admit','settle','release','renew')),
    payload_hash text NOT NULL, payload jsonb NOT NULL,
    state text NOT NULL CHECK (state IN ('inflight','unknown','confirmed','not_applied','manual_resolution_required')),
    epoch bigint NOT NULL DEFAULT 1 CHECK (epoch > 0), attempts integer NOT NULL DEFAULT 1 CHECK (attempts > 0),
    lookups integer NOT NULL DEFAULT 0 CHECK (lookups >= 0),
    lease_until timestamptz NOT NULL, proof_ref text,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id,id), FOREIGN KEY (tenant_id,admission_key) REFERENCES ai_agt.accounting_reservation(tenant_id,id)
);
CREATE UNIQUE INDEX accounting_one_pending_operation ON ai_agt.accounting_operation(tenant_id,admission_key)
    WHERE state IN ('inflight','unknown','manual_resolution_required');

-- Cache
CREATE TABLE ai_agt.model_cache_warm (
 tenant_id text NOT NULL,id text NOT NULL,request_hash text NOT NULL,key_id text NOT NULL,profile_hash text NOT NULL,
 estimate bigint NOT NULL CHECK(estimate>=0),created_at timestamptz NOT NULL,expires_at timestamptz NOT NULL,
 intent jsonb NOT NULL,status text NOT NULL CHECK(status IN ('pending','sent','known','unknown','accounted')),
 reservation_ref text,usage jsonb NOT NULL,usage_hash text NOT NULL,descriptor jsonb,
 version bigint NOT NULL DEFAULT 0 CHECK(version>=0),updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 PRIMARY KEY(tenant_id,id),CHECK(tenant_id<>'' AND id<>''),CHECK(expires_at>created_at)
);
CREATE TABLE ai_agt.model_cache_fence (
 tenant_id text NOT NULL,id text NOT NULL,reason text NOT NULL,created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 PRIMARY KEY(tenant_id,id)
);
CREATE TABLE ai_agt.model_cache_entry (
 tenant_id text NOT NULL,id text NOT NULL,document jsonb NOT NULL,state text NOT NULL CHECK(state IN ('active','invalidated')),
 created_at timestamptz NOT NULL,expires_at timestamptz NOT NULL,last_used timestamptz NOT NULL,warm_id text,invalidated_at timestamptz,
 version bigint NOT NULL DEFAULT 0 CHECK(version>=0),PRIMARY KEY(tenant_id,id),
 FOREIGN KEY(tenant_id,warm_id) REFERENCES ai_agt.model_cache_warm(tenant_id,id),CHECK(expires_at>created_at)
);
CREATE TABLE ai_agt.model_cache_delete (
 tenant_id text NOT NULL,id text NOT NULL,key_id text NOT NULL,descriptor jsonb NOT NULL,
 status text NOT NULL CHECK(status IN ('pending','unknown','unsupported','deleted','expired','local_only')),
 receipt_ref text,expires_at timestamptz NOT NULL,next_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 version bigint NOT NULL DEFAULT 0 CHECK(version>=0),created_at timestamptz NOT NULL DEFAULT clock_timestamp(),updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 PRIMARY KEY(tenant_id,id),CHECK((status='deleted')=(receipt_ref IS NOT NULL))
);
CREATE INDEX model_cache_warm_pending ON ai_agt.model_cache_warm(tenant_id,updated_at) WHERE status<>'accounted';
CREATE INDEX model_cache_delete_pending ON ai_agt.model_cache_delete(tenant_id,next_at) WHERE status IN ('pending','unknown','unsupported');

-- Context
CREATE TABLE ai_agt.context_snapshots (
    tenant_id text NOT NULL,
    id text NOT NULL,
    revision integer NOT NULL CHECK (revision = 1),
    content_hash text NOT NULL,
    scope_hash text NOT NULL,
    manifest_json text NOT NULL,
    manifest_hash text NOT NULL,
    PRIMARY KEY (tenant_id, id)
);
-- No rendered prompt, raw tool payload or plaintext diagnostics column.

-- Deployments
CREATE TABLE ai_agt.deployment_catalog (
    tenant_id text NOT NULL, id text NOT NULL, content_hash text NOT NULL, document_json text NOT NULL,
    admin text NOT NULL DEFAULT 'disabled' CHECK (admin IN ('enabled','draining','disabled','quarantined','retired','incident_blocked')),
    health text NOT NULL DEFAULT 'unknown' CHECK (health IN ('healthy','degraded','unavailable','unknown')),
    state_version bigint NOT NULL DEFAULT 1 CHECK (state_version > 0),
    PRIMARY KEY (tenant_id,id)
);
CREATE TABLE ai_agt.deployment_qualifications (
    tenant_id text NOT NULL, id text NOT NULL, deployment_id text NOT NULL, content_hash text NOT NULL, document_json text NOT NULL,
    PRIMARY KEY (tenant_id,id), FOREIGN KEY (tenant_id,deployment_id) REFERENCES ai_agt.deployment_catalog(tenant_id,id)
);
CREATE TABLE ai_agt.deployment_emergencies (
    tenant_id text NOT NULL, id text NOT NULL, content_hash text NOT NULL, document_json text NOT NULL,
    active boolean NOT NULL DEFAULT true, state_version bigint NOT NULL DEFAULT 1 CHECK (state_version > 0),
    PRIMARY KEY (tenant_id,id)
);
CREATE TABLE ai_agt.deployment_traces (
    tenant_id text NOT NULL, id text NOT NULL, content_hash text NOT NULL, document_json text NOT NULL,
    PRIMARY KEY (tenant_id,id)
);

-- Profiles
CREATE TABLE ai_agt.profile_bundles (
    tenant_id text NOT NULL,
    id text NOT NULL,
    version bigint NOT NULL CHECK (version BETWEEN 1 AND 9007199254740991),
    content_hash text NOT NULL CHECK (content_hash ~ '^sha-256:[0-9a-f]{64}$'),
    manifest jsonb NOT NULL CHECK (jsonb_typeof(manifest)='object'),
    state text NOT NULL CHECK (state IN ('draft','validated','published','deprecated','retired')),
    revision bigint NOT NULL CHECK (revision BETWEEN 1 AND 9007199254740991),
    issues jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(issues)='array'),
    PRIMARY KEY (tenant_id,id,version),
    UNIQUE (tenant_id,id,version,content_hash),
    CHECK ((manifest->>'id'=id AND (manifest->>'version')::bigint=version AND manifest->>'content_hash'=content_hash) IS TRUE),
    CHECK ((manifest->'owner'=jsonb_build_object('kind','tenant','tenant_id',tenant_id)) IS TRUE)
);

CREATE FUNCTION ai_agt.profile_bundle_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF TG_OP='INSERT' THEN
        IF NEW.state<>'draft' OR NEW.revision<>1 THEN RAISE EXCEPTION 'Publication starts in draft' USING ERRCODE='23514'; END IF;
        RETURN NEW;
    END IF;
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Profile history is retained' USING ERRCODE='23514'; END IF;
    IF (NEW.tenant_id,NEW.id,NEW.version) IS DISTINCT FROM (OLD.tenant_id,OLD.id,OLD.version)
        OR NEW.revision<>OLD.revision+1 THEN
        RAISE EXCEPTION 'Profile identity/revision conflict' USING ERRCODE='23514';
    END IF;
    IF OLD.state<>'draft' AND (NEW.manifest,NEW.content_hash) IS DISTINCT FROM (OLD.manifest,OLD.content_hash) THEN
        RAISE EXCEPTION 'Validated/published content is immutable' USING ERRCODE='23514';
    END IF;
    IF NOT ((OLD.state='draft' AND NEW.state IN ('draft','validated'))
        OR (OLD.state='validated' AND NEW.state='published')
        OR (OLD.state='published' AND NEW.state='deprecated')
        OR (OLD.state='deprecated' AND NEW.state='retired')) THEN
        RAISE EXCEPTION 'Illegal publication transition' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER profile_bundle_guard BEFORE INSERT OR UPDATE OR DELETE ON ai_agt.profile_bundles
    FOR EACH ROW EXECUTE FUNCTION ai_agt.profile_bundle_guard();

CREATE TABLE ai_agt.profile_assignments (
    tenant_id text NOT NULL,
    id text NOT NULL,
    revision bigint NOT NULL CHECK (revision BETWEEN 1 AND 9007199254740991),
    bundle_id text NOT NULL,
    bundle_version bigint NOT NULL,
    bundle_hash text NOT NULL,
    definition jsonb NOT NULL,
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,bundle_id,bundle_version,bundle_hash) REFERENCES ai_agt.profile_bundles(tenant_id,id,version,content_hash)
);

CREATE TABLE ai_agt.profile_session_versions (
    tenant_id text NOT NULL,
    session_id text NOT NULL,
    revision bigint NOT NULL CHECK (revision BETWEEN 1 AND 9007199254740991),
    bundle_id text NOT NULL,
    bundle_version bigint NOT NULL,
    bundle_hash text NOT NULL,
    reason text NOT NULL CHECK (length(reason) BETWEEN 1 AND 1024),
    compatibility_ref text NOT NULL,
    actor_ref text NOT NULL,
    command_ref text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id,session_id,revision),
    FOREIGN KEY (tenant_id,bundle_id,bundle_version,bundle_hash) REFERENCES ai_agt.profile_bundles(tenant_id,id,version,content_hash)
);
CREATE TABLE ai_agt.profile_session_heads (
    tenant_id text NOT NULL,
    session_id text NOT NULL,
    instance_id text NOT NULL,
    revision bigint NOT NULL,
    PRIMARY KEY (tenant_id,session_id),
    FOREIGN KEY (tenant_id,instance_id) REFERENCES ai_agt.profile_assignments(tenant_id,id),
    FOREIGN KEY (tenant_id,session_id,revision) REFERENCES ai_agt.profile_session_versions(tenant_id,session_id,revision) DEFERRABLE INITIALLY DEFERRED
);
CREATE TABLE ai_agt.profile_commands (
    tenant_id text NOT NULL,
    id text NOT NULL,
    request_hash text NOT NULL,
    receipt jsonb NOT NULL,
    PRIMARY KEY (tenant_id,id)
);
CREATE FUNCTION ai_agt.profile_append_only() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    RAISE EXCEPTION 'Immutable profile receipt/history' USING ERRCODE='23514';
END $$;
CREATE TRIGGER profile_history_guard BEFORE UPDATE OR DELETE ON ai_agt.profile_session_versions
    FOR EACH ROW EXECUTE FUNCTION ai_agt.profile_append_only();
CREATE TRIGGER profile_command_guard BEFORE UPDATE OR DELETE ON ai_agt.profile_commands
    FOR EACH ROW EXECUTE FUNCTION ai_agt.profile_append_only();

CREATE FUNCTION ai_agt.profile_assignment_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Instance assignment identity is retained' USING ERRCODE='23514'; END IF;
    IF (NEW.tenant_id,NEW.id,NEW.definition) IS DISTINCT FROM (OLD.tenant_id,OLD.id,OLD.definition)
        OR NEW.revision<>OLD.revision+1 THEN
        RAISE EXCEPTION 'Immutable instance definition / assignment CAS' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER profile_assignment_guard BEFORE UPDATE OR DELETE ON ai_agt.profile_assignments
    FOR EACH ROW EXECUTE FUNCTION ai_agt.profile_assignment_guard();
CREATE FUNCTION ai_agt.profile_head_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Session pin identity is retained' USING ERRCODE='23514'; END IF;
    IF (NEW.tenant_id,NEW.session_id,NEW.instance_id) IS DISTINCT FROM (OLD.tenant_id,OLD.session_id,OLD.instance_id)
        OR NEW.revision<>OLD.revision+1 THEN
        RAISE EXCEPTION 'Session retarget requires next audited revision' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER profile_head_guard BEFORE UPDATE OR DELETE ON ai_agt.profile_session_heads
    FOR EACH ROW EXECUTE FUNCTION ai_agt.profile_head_guard();

-- Qualification
CREATE TABLE ai_agt.qualification_snapshots (
    tenant_id text NOT NULL, id text NOT NULL, content_hash text NOT NULL, document_json text NOT NULL,
    tuple_hash text NOT NULL, issued_at timestamptz NOT NULL,
    decision text NOT NULL CHECK (decision IN ('qualified','rejected','insufficient_evidence')),
    PRIMARY KEY (tenant_id,id)
);
CREATE INDEX qualification_tuple_lookup ON ai_agt.qualification_snapshots (tenant_id,tuple_hash,issued_at DESC);
CREATE TABLE ai_agt.qualification_policies (
    tenant_id text NOT NULL, id text NOT NULL, content_hash text NOT NULL, document_json text NOT NULL,
    stable_id text NOT NULL, canary_id text,
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,stable_id) REFERENCES ai_agt.qualification_snapshots(tenant_id,id),
    FOREIGN KEY (tenant_id,canary_id) REFERENCES ai_agt.qualification_snapshots(tenant_id,id)
);
CREATE TABLE ai_agt.qualification_heads (
    tenant_id text NOT NULL, id text NOT NULL, revision bigint NOT NULL CHECK (revision > 0), policy_id text NOT NULL,
    PRIMARY KEY (tenant_id,id), FOREIGN KEY (tenant_id,policy_id) REFERENCES ai_agt.qualification_policies(tenant_id,id)
);
CREATE TABLE ai_agt.qualification_audit (
    tenant_id text NOT NULL, id text NOT NULL, content_hash text NOT NULL, document_json text NOT NULL,
    scope_id text NOT NULL, revision bigint NOT NULL, stable_id text NOT NULL,
    PRIMARY KEY (tenant_id,id), UNIQUE (tenant_id,scope_id,revision),
    FOREIGN KEY (tenant_id,stable_id) REFERENCES ai_agt.qualification_snapshots(tenant_id,id)
);
CREATE TABLE ai_agt.qualification_pins (
    tenant_id text NOT NULL, id text NOT NULL, content_hash text NOT NULL, document_json text NOT NULL,
    policy_id text NOT NULL, snapshot_id text NOT NULL, is_canary boolean NOT NULL,
    PRIMARY KEY (tenant_id,id),
    FOREIGN KEY (tenant_id,policy_id) REFERENCES ai_agt.qualification_policies(tenant_id,id),
    FOREIGN KEY (tenant_id,snapshot_id) REFERENCES ai_agt.qualification_snapshots(tenant_id,id)
);
CREATE FUNCTION ai_agt.qualification_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN
    RAISE EXCEPTION 'qualification records are append-only' USING ERRCODE = '23514';
END;
$$;
CREATE TRIGGER qualification_snapshot_immutable BEFORE UPDATE OR DELETE ON ai_agt.qualification_snapshots
    FOR EACH ROW EXECUTE FUNCTION ai_agt.qualification_immutable();
CREATE TRIGGER qualification_policy_immutable BEFORE UPDATE OR DELETE ON ai_agt.qualification_policies
    FOR EACH ROW EXECUTE FUNCTION ai_agt.qualification_immutable();
CREATE TRIGGER qualification_pin_immutable BEFORE UPDATE OR DELETE ON ai_agt.qualification_pins
    FOR EACH ROW EXECUTE FUNCTION ai_agt.qualification_immutable();
CREATE TRIGGER qualification_audit_immutable BEFORE UPDATE OR DELETE ON ai_agt.qualification_audit
    FOR EACH ROW EXECUTE FUNCTION ai_agt.qualification_immutable();

-- Summaries
CREATE TABLE ai_agt.working_versions(tenant_id text NOT NULL,branch text NOT NULL,version bigint NOT NULL CHECK(version>0),content_hash text NOT NULL,payload text NOT NULL,PRIMARY KEY(tenant_id,branch,version));
CREATE TABLE ai_agt.working_heads(tenant_id text NOT NULL,branch text NOT NULL,version bigint NOT NULL,PRIMARY KEY(tenant_id,branch),FOREIGN KEY(tenant_id,branch,version) REFERENCES ai_agt.working_versions);
CREATE TABLE ai_agt.summary_versions(tenant_id text NOT NULL,branch text NOT NULL,version bigint NOT NULL CHECK(version>0),id text NOT NULL,content_hash text NOT NULL,through_turn bigint NOT NULL CHECK(through_turn>=0),payload text NOT NULL,PRIMARY KEY(tenant_id,branch,version),UNIQUE(tenant_id,id));
CREATE TABLE ai_agt.summary_heads(tenant_id text NOT NULL,branch text NOT NULL,version bigint NOT NULL,PRIMARY KEY(tenant_id,branch),FOREIGN KEY(tenant_id,branch,version) REFERENCES ai_agt.summary_versions);
CREATE TABLE ai_agt.history_source_pins(tenant_id text NOT NULL,source_id text NOT NULL,source_version text NOT NULL,branch text NOT NULL,turn bigint NOT NULL,content_hash text NOT NULL,PRIMARY KEY(tenant_id,source_id,source_version));
CREATE TABLE ai_agt.source_tombstones(tenant_id text NOT NULL,source_id text NOT NULL,source_version text NOT NULL,reason text NOT NULL CHECK(reason IN ('source_revoked','source_deleted','source_corrected','consent_revoked')),PRIMARY KEY(tenant_id,source_id,source_version,reason));
CREATE TABLE ai_agt.derived_refs(tenant_id text NOT NULL,id text NOT NULL,kind text NOT NULL CHECK(kind IN ('summary','candidate','history_index','context_cache')),source_hash text NOT NULL,invalid_reason text,PRIMARY KEY(tenant_id,id));
CREATE TABLE ai_agt.source_edges(tenant_id text NOT NULL,derived_id text NOT NULL,source_id text NOT NULL,source_version text NOT NULL,PRIMARY KEY(tenant_id,derived_id,source_id,source_version),FOREIGN KEY(tenant_id,derived_id) REFERENCES ai_agt.derived_refs,FOREIGN KEY(tenant_id,source_id,source_version) REFERENCES ai_agt.history_source_pins);
CREATE TABLE ai_agt.derived_runs(tenant_id text NOT NULL,derived_id text NOT NULL,run_id text NOT NULL,PRIMARY KEY(tenant_id,derived_id,run_id),FOREIGN KEY(tenant_id,derived_id) REFERENCES ai_agt.derived_refs);
CREATE TABLE ai_agt.historical_source_markers(tenant_id text NOT NULL,run_id text NOT NULL,source_id text NOT NULL,reason text NOT NULL,PRIMARY KEY(tenant_id,run_id,source_id,reason));
-- No exact transcript, summary view bytes, candidate value or diagnostic payload columns.

-- Usage
CREATE TABLE ai_agt.accounting_usage (
    tenant_id text NOT NULL, id text NOT NULL, invocation_id text NOT NULL,
    usage_version bigint NOT NULL CHECK (usage_version > 0),
    payload_hash text NOT NULL, document jsonb NOT NULL,
    supersedes text, created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id,id), UNIQUE (tenant_id,invocation_id,usage_version),
    FOREIGN KEY (tenant_id,supersedes) REFERENCES ai_agt.accounting_usage(tenant_id,id),
    CHECK (tenant_id <> '' AND id <> '' AND payload_hash ~ '^sha-256:[0-9a-f]{64}$')
);
CREATE FUNCTION ai_agt.accounting_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, ai_agt, pg_temp AS $$
BEGIN RAISE EXCEPTION 'immutable accounting fact' USING ERRCODE='23514'; END $$;
CREATE TRIGGER accounting_immutable BEFORE UPDATE OR DELETE ON ai_agt.accounting_usage
    FOR EACH ROW EXECUTE FUNCTION ai_agt.accounting_immutable();
CREATE TABLE ai_agt.accounting_export (
    tenant_id text NOT NULL, id text NOT NULL,
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','claimed','unknown','exported','quarantined','manual_resolution_required')),
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0), epoch bigint NOT NULL DEFAULT 0 CHECK (epoch >= 0),
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0), lease_until timestamptz,
    next_at timestamptz NOT NULL DEFAULT clock_timestamp(), ack_hash text,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (tenant_id,id), FOREIGN KEY (tenant_id,id) REFERENCES ai_agt.accounting_usage(tenant_id,id)
);
CREATE INDEX accounting_export_pending ON ai_agt.accounting_export(tenant_id,next_at) WHERE status IN ('pending','claimed','unknown');
CREATE TABLE ai_agt.accounting_quarantine (
    tenant_id text NOT NULL, id text NOT NULL, incoming_hash text NOT NULL, accepted_hash text NOT NULL,
    code text NOT NULL CHECK (code IN ('USAGE_PAYLOAD_CONFLICT','ADMISSION_PAYLOAD_CONFLICT')),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(), PRIMARY KEY (tenant_id,id,incoming_hash)
);
