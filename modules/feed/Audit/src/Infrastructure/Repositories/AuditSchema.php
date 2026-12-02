<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Wire\Server\WireCommandStore;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class AuditSchema
{
    public function install(): void
    {
        if ((int) DB::scalar('SHOW server_version_num') < 190000) {
            throw new RuntimeException('EventsAudit requires PostgreSQL 19.');
        }
        if (!DB::scalar("SELECT pg_has_role(current_user, 'comms_social_maintenance', 'SET')")) {
            throw new RuntimeException('Grant comms_social_migrator SET on comms_social_maintenance for the audit migration.');
        }
        if (!DB::scalar("SELECT has_schema_privilege('comms_social_maintenance', 'audit', 'CREATE')")) {
            DB::statement('GRANT CREATE ON SCHEMA audit TO comms_social_maintenance');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE audit.sys_audit_log (
                id uuid NOT NULL DEFAULT uuidv7(),
                seq bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                tx_id xid8 NOT NULL DEFAULT pg_current_xact_id(),
                company_id uuid,
                actor_json jsonb NOT NULL,
                action text NOT NULL,
                entity_type text NOT NULL,
                entity_id text NOT NULL,
                before_diff jsonb,
                after_diff jsonb,
                operation_id text NOT NULL,
                traceparent text,
                redaction_version smallint NOT NULL DEFAULT 1,
                leaf_hash bytea NOT NULL CHECK (octet_length(leaf_hash) = 32),
                pii_diff_ciphertext bytea,
                pii_subject_key_id uuid,
                CHECK (jsonb_typeof(actor_json) = 'object'
                    AND actor_json - ARRAY['type', 'id', 'active_role_id', 'ip_hash', 'user_agent_hash'] = '{}'::jsonb
                    AND actor_json ? 'type' AND actor_json->>'type' IS NOT NULL
                    AND actor_json->>'type' IN ('human', 'user', 'ai_agent', 'service', 'system', 'anonymous')
                    AND (NOT actor_json ? 'id' OR (jsonb_typeof(actor_json->'id') = 'string'
                        AND actor_json->>'id' ~ '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'))
                    AND (NOT actor_json ? 'active_role_id' OR (jsonb_typeof(actor_json->'active_role_id') = 'string'
                        AND actor_json->>'active_role_id' ~ '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'))
                    AND (NOT actor_json ? 'ip_hash' OR (jsonb_typeof(actor_json->'ip_hash') = 'string'
                        AND actor_json->>'ip_hash' ~ '^[a-zA-Z0-9_-]{1,64}:[a-f0-9]{64}$'))
                    AND (NOT actor_json ? 'user_agent_hash' OR (jsonb_typeof(actor_json->'user_agent_hash') = 'string'
                        AND actor_json->>'user_agent_hash' ~ '^[a-zA-Z0-9_-]{1,64}:[a-f0-9]{64}$'))
                    AND (actor_json->>'type' NOT IN ('system', 'anonymous')
                        OR NOT (actor_json ?| ARRAY['id', 'active_role_id']))
                    AND (actor_json->>'type' <> 'anonymous'
                        OR (traceparent IS NULL AND NOT (actor_json ?| ARRAY['ip_hash', 'user_agent_hash'])))),
                CHECK (length(action) <= 128 AND action ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,5}$'),
                CHECK (entity_type ~ '^[a-z][a-z_]{0,47}$'),
                CHECK (entity_id ~ '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'),
                CHECK (operation_id ~ '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'),
                CHECK (traceparent IS NULL OR traceparent ~ '^00-[a-f0-9]{32}-[a-f0-9]{16}-[a-f0-9]{2}$'),
                CHECK (before_diff IS NULL OR before_diff = '{"changed":true,"redacted":"pii_v1"}'::jsonb),
                CHECK (after_diff IS NULL OR after_diff = '{"changed":true,"redacted":"pii_v1"}'::jsonb),
                CHECK (octet_length(pii_diff_ciphertext) BETWEEN 1 AND 65536),
                CHECK ((pii_diff_ciphertext IS NULL) = (pii_subject_key_id IS NULL)),
                PRIMARY KEY (created_at, seq),
                UNIQUE (created_at, id)
            ) PARTITION BY RANGE (created_at);
            CREATE INDEX ON audit.sys_audit_log USING brin (created_at, seq)
                WITH (pages_per_range = 32, autosummarize = on);
            -- Stock PostgreSQL has no BRIN operator class for xid8. Numeric preserves its unsigned range.
            CREATE INDEX ON audit.sys_audit_log USING brin ((tx_id::text::numeric))
                WITH (pages_per_range = 32, autosummarize = on);
            CREATE INDEX ON audit.sys_audit_log (tx_id, seq);
            CREATE INDEX ON audit.sys_audit_log (company_id, created_at DESC, seq DESC);
            CREATE INDEX ON audit.sys_audit_log (id);

            CREATE TABLE audit.sys_audit_append_receipts (
                operation_id text PRIMARY KEY,
                company_id uuid,
                event_id uuid NOT NULL,
                input_hash text NOT NULL CHECK (length(input_hash) = 64)
            );
            CREATE INDEX ON audit.sys_audit_append_receipts (company_id, operation_id);

            CREATE TABLE audit.sys_audit_encryption_intents (
                operation_id text PRIMARY KEY,
                company_id uuid,
                subject_id uuid NOT NULL,
                input_hash text NOT NULL CHECK (length(input_hash) = 64)
            );
            CREATE INDEX ON audit.sys_audit_encryption_intents (company_id, operation_id);

            CREATE TABLE audit.sys_audit_outbox_pending (
                event_id uuid PRIMARY KEY,
                account_id uuid NOT NULL,
                consumers text[] NOT NULL,
                occurred_at_ms bigint NOT NULL,
                tx_id xid8 NOT NULL DEFAULT pg_current_xact_id(),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE INDEX ON audit.sys_audit_outbox_pending (tx_id, event_id);

            CREATE TABLE audit.sys_audit_transport_state (
                account_id uuid PRIMARY KEY,
                sampled_at timestamptz NOT NULL,
                published_count bigint,
                eps_since timestamptz,
                oldest_since timestamptz
            );

            CREATE TABLE audit.audit_merkle_roots (
                seal_seq bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                partition_name text NOT NULL,
                tx_id_min xid8 NOT NULL,
                tx_id_max xid8 NOT NULL,
                seq_min bigint NOT NULL,
                seq_max bigint NOT NULL,
                leaf_count integer NOT NULL CHECK (leaf_count BETWEEN 1 AND 10000),
                merkle_root bytea NOT NULL CHECK (octet_length(merkle_root) = 32),
                prev_chain_hash bytea NOT NULL CHECK (octet_length(prev_chain_hash) = 32),
                chain_hash bytea NOT NULL UNIQUE CHECK (octet_length(chain_hash) = 32),
                signing_key_id text NOT NULL,
                ed25519_signature bytea NOT NULL CHECK (octet_length(ed25519_signature) = 64),
                external_anchor_ref text NOT NULL CHECK (length(external_anchor_ref) BETWEEN 1 AND 1024),
                sealed_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (partition_name, tx_id_max, seq_max),
                CHECK (ROW(tx_id_min, seq_min) <= ROW(tx_id_max, seq_max))
            );

            CREATE TABLE audit.sys_audit_seal_intent (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                plan jsonb NOT NULL,
                signature jsonb
            );

            CREATE TABLE audit.audit_merkle_members (
                event_id uuid NOT NULL,
                created_at timestamptz(6) NOT NULL,
                company_id uuid,
                seal_seq bigint NOT NULL REFERENCES audit.audit_merkle_roots,
                leaf_index integer NOT NULL CHECK (leaf_index >= 0),
                inclusion_path jsonb NOT NULL,
                PRIMARY KEY (event_id, created_at),
                UNIQUE (seal_seq, leaf_index)
            );
            CREATE INDEX ON audit.audit_merkle_members (company_id, created_at, event_id);

            CREATE TABLE audit.sys_audit_archive_intents (
                partition_name text PRIMARY KEY,
                final_seal_seq bigint REFERENCES audit.audit_merkle_roots,
                row_count bigint NOT NULL CHECK (row_count >= 0),
                lock_until timestamptz(6) NOT NULL,
                CHECK ((row_count = 0) = (final_seal_seq IS NULL))
            );
            CREATE TABLE audit.sys_audit_archive_manifest (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                partition_name text NOT NULL UNIQUE,
                range_from timestamptz(6) NOT NULL,
                range_to timestamptz(6) NOT NULL,
                row_count bigint NOT NULL CHECK (row_count >= 0),
                final_seal_seq bigint REFERENCES audit.audit_merkle_roots,
                s3_uri text NOT NULL,
                s3_object_lock_until timestamptz(6) NOT NULL,
                sha256_zstd_jsonl bytea NOT NULL CHECK (octet_length(sha256_zstd_jsonl) = 32),
                signing_key_id text NOT NULL,
                ed25519_signature bytea NOT NULL CHECK (octet_length(ed25519_signature) = 64),
                archived_at timestamptz(6) NOT NULL DEFAULT clock_timestamp()
            );

            CREATE TABLE audit.sys_erasure_certificates (
                certificate_id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid,
                subject_hash_sha256 bytea NOT NULL CHECK (octet_length(subject_hash_sha256) = 32),
                legal_basis text NOT NULL,
                erasure_method text NOT NULL,
                affected_categories text[] NOT NULL,
                operator_identity_id uuid NOT NULL,
                merkle_anchor_seq bigint NOT NULL REFERENCES audit.audit_merkle_roots,
                retain_until timestamptz(6) NOT NULL DEFAULT clock_timestamp() + interval '3 years',
                erased_at timestamptz(6) NOT NULL DEFAULT clock_timestamp()
            );
            CREATE INDEX ON audit.sys_erasure_certificates (company_id, erased_at DESC);

            CREATE FUNCTION audit.reject_audit_mutation() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, audit, pg_temp AS $$
            BEGIN
                RAISE EXCEPTION 'Audit history is append-only' USING ERRCODE = '42501';
            END $$;
            REVOKE ALL ON FUNCTION audit.reject_audit_mutation() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.reject_audit_mutation() TO comms_social_maintenance;

            CREATE TRIGGER trg_sys_audit_log_no_ud BEFORE UPDATE OR DELETE ON audit.sys_audit_log
                FOR EACH ROW EXECUTE FUNCTION audit.reject_audit_mutation();
            CREATE TRIGGER trg_sys_audit_log_no_ud_statement BEFORE UPDATE OR DELETE ON audit.sys_audit_log
                FOR EACH STATEMENT EXECUTE FUNCTION audit.reject_audit_mutation();
            CREATE TRIGGER trg_sys_audit_log_no_trunc BEFORE TRUNCATE ON audit.sys_audit_log
                FOR EACH STATEMENT EXECUTE FUNCTION audit.reject_audit_mutation();

            CREATE FUNCTION audit.require_current_audit_month() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, audit, pg_temp AS $$
            BEGIN
                IF (current_user IN ('comms_social_runtime', 'comms_social_worker')) AND
                    (NEW.created_at IS NULL OR date_trunc('month', NEW.created_at, 'UTC')
                        <> date_trunc('month', clock_timestamp(), 'UTC')
                     OR NEW.tx_id IS DISTINCT FROM pg_current_xact_id()) THEN
                    RAISE EXCEPTION 'Audit inserts require the current transaction and UTC month'
                        USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION audit.require_current_audit_month() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.require_current_audit_month() TO comms_social_maintenance;
            CREATE TRIGGER trg_sys_audit_log_insert BEFORE INSERT ON audit.sys_audit_log
                FOR EACH ROW EXECUTE FUNCTION audit.require_current_audit_month();
            SQL);

        $wire = new WireCommandStore('audit', 'sys_audit_wire_commands', false);
        DB::unprepared($wire->schemaSql('flexcrm.account_id'));
        (new AuditPolicies())->install();
        $partitions = new PgAuditPartitions(DB::connection());
        $partitions->createUpcoming();
        foreach ($partitions->attached() as $partition) {
            DB::statement("ALTER TABLE audit.{$partition->name} OWNER TO comms_social_maintenance");
        }
        DB::statement('ALTER TABLE audit.sys_audit_log OWNER TO comms_social_maintenance');
    }
}
