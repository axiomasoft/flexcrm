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

            CREATE TABLE IF NOT EXISTS audit.sys_audit_partition_claims (
                partition_name text PRIMARY KEY,
                operation text NOT NULL CHECK (operation IN ('detach', 'drop')),
                claim_token uuid NOT NULL,
                claimed_by text NOT NULL,
                claimed_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                lease_until timestamptz(6) NOT NULL
            );
            REVOKE ALL ON audit.sys_audit_partition_claims FROM PUBLIC, feed_runtime, feed_worker;

            CREATE TABLE IF NOT EXISTS audit.legal_holds (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                partition_name text,
                legal_basis_code text NOT NULL,
                status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'released')),
                retain_until timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );

            CREATE FUNCTION audit.reject_audit_mutation() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER
                SET search_path = pg_catalog, audit, ext, pg_temp AS $$
            BEGIN
                RAISE EXCEPTION 'Audit history is append-only' USING ERRCODE = '42501';
            END $$;
            REVOKE ALL ON FUNCTION audit.reject_audit_mutation() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.reject_audit_mutation() TO feed_owner, feed_migrator, feed_maintenance;

            CREATE TRIGGER trg_sys_audit_log_no_ud BEFORE UPDATE OR DELETE ON audit.sys_audit_log
                FOR EACH ROW EXECUTE FUNCTION audit.reject_audit_mutation();
            CREATE TRIGGER trg_sys_audit_log_no_ud_statement BEFORE UPDATE OR DELETE ON audit.sys_audit_log
                FOR EACH STATEMENT EXECUTE FUNCTION audit.reject_audit_mutation();
            CREATE TRIGGER trg_sys_audit_log_no_trunc BEFORE TRUNCATE ON audit.sys_audit_log
                FOR EACH STATEMENT EXECUTE FUNCTION audit.reject_audit_mutation();

            CREATE FUNCTION audit.require_current_audit_month() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, audit, ext, pg_temp AS $$
            BEGIN
                IF (current_user IN ('feed_runtime', 'feed_worker')) AND
                    (NEW.created_at IS NULL OR date_trunc('month', NEW.created_at, 'UTC')
                        <> date_trunc('month', clock_timestamp(), 'UTC')
                     OR NEW.tx_id IS DISTINCT FROM pg_current_xact_id()) THEN
                    RAISE EXCEPTION 'Audit inserts require the current transaction and UTC month'
                        USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION audit.require_current_audit_month() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.require_current_audit_month() TO feed_owner, feed_migrator, feed_maintenance;
            CREATE TRIGGER trg_sys_audit_log_insert BEFORE INSERT ON audit.sys_audit_log
                FOR EACH ROW EXECUTE FUNCTION audit.require_current_audit_month();

            CREATE OR REPLACE FUNCTION audit.ensure_partition_v1(p_month date) RETURNS text
                LANGUAGE plpgsql SECURITY DEFINER
                SET search_path = pg_catalog, audit, ext, pg_temp AS $$
            DECLARE
                v_start timestamptz;
                v_end timestamptz;
                v_part_name text;
            BEGIN
                IF current_user NOT IN ('feed_owner', 'feed_migrator') THEN
                    RAISE EXCEPTION 'Unauthorized audit partition caller: %', current_user USING ERRCODE = '42501';
                END IF;
                v_start := date_trunc('month', p_month::timestamptz AT TIME ZONE 'UTC') AT TIME ZONE 'UTC';
                v_end := v_start + interval '1 month';
                v_part_name := format('sys_audit_log_%s', to_char(v_start AT TIME ZONE 'UTC', 'YYYY_MM'));

                IF to_regclass(format('audit.%I', v_part_name)) IS NOT NULL THEN
                    RETURN v_part_name;
                END IF;

                EXECUTE format(
                    'CREATE TABLE audit.%I PARTITION OF audit.sys_audit_log FOR VALUES FROM (%L) TO (%L)',
                    v_part_name, v_start, v_end
                );
                EXECUTE format('ALTER TABLE audit.%I ENABLE ROW LEVEL SECURITY', v_part_name);
                EXECUTE format('ALTER TABLE audit.%I FORCE ROW LEVEL SECURITY', v_part_name);
                EXECUTE format('REVOKE ALL ON audit.%I FROM PUBLIC, feed_runtime, feed_worker', v_part_name);
                EXECUTE format('GRANT MAINTAIN, SELECT ON audit.%I TO feed_maintenance', v_part_name);
                IF EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = 'flexcrm_archiver') THEN
                    EXECUTE format('GRANT SELECT ON audit.%I TO flexcrm_archiver', v_part_name);
                END IF;
                EXECUTE format(
                    'CREATE POLICY audit_maintenance_read ON audit.%I FOR SELECT TO feed_maintenance USING ((SELECT NULLIF(current_setting(''flexcrm.account_id'', true), '''')::uuid) IS NOT NULL AND (SELECT current_setting(''flexcrm.company_mode'', true)) = ''system'')',
                    v_part_name
                );
                EXECUTE format(
                    'CREATE POLICY audit_runtime_deny_select ON audit.%I FOR SELECT TO feed_runtime, feed_worker USING (false)',
                    v_part_name
                );
                EXECUTE format(
                    'CREATE POLICY audit_runtime_deny_insert ON audit.%I FOR INSERT TO feed_runtime, feed_worker WITH CHECK (false)',
                    v_part_name
                );
                EXECUTE format(
                    'CREATE POLICY audit_runtime_deny_update ON audit.%I FOR UPDATE TO feed_runtime, feed_worker USING (false) WITH CHECK (false)',
                    v_part_name
                );
                EXECUTE format(
                    'CREATE POLICY audit_runtime_deny_delete ON audit.%I FOR DELETE TO feed_runtime, feed_worker USING (false)',
                    v_part_name
                );
                EXECUTE format(
                    'CREATE TRIGGER trg_sys_audit_log_no_ud_statement BEFORE UPDATE OR DELETE ON audit.%I FOR EACH STATEMENT EXECUTE FUNCTION audit.reject_audit_mutation()',
                    v_part_name
                );
                EXECUTE format(
                    'CREATE TRIGGER trg_sys_audit_log_no_trunc BEFORE TRUNCATE ON audit.%I FOR EACH STATEMENT EXECUTE FUNCTION audit.reject_audit_mutation()',
                    v_part_name
                );

                RETURN v_part_name;
            END $$;
            REVOKE ALL ON FUNCTION audit.ensure_partition_v1(date) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.ensure_partition_v1(date) TO feed_owner, feed_migrator;

            CREATE OR REPLACE FUNCTION audit.assert_partition_detachable_v1(
                p_part_name text,
                p_pitr_window interval DEFAULT interval '35 days',
                p_require_manifest boolean DEFAULT false
            ) RETURNS boolean
                LANGUAGE plpgsql STABLE SECURITY DEFINER
                SET search_path = pg_catalog, audit, ext, pg_temp AS $$
            DECLARE
                v_upper_bound timestamptz;
                v_tenant_hold boolean := false;
                v_audit_holds integer := 0;
                v_prepared boolean := false;
            BEGIN
                IF current_user NOT IN ('feed_owner', 'feed_migrator', 'feed_maintenance') THEN
                    RAISE EXCEPTION 'Unauthorized audit partition detach check caller: %', current_user USING ERRCODE = '42501';
                END IF;
                IF p_part_name !~ '^sys_audit_log_[0-9]{4}_(0[1-9]|1[0-2])$' THEN
                    RAISE EXCEPTION 'Invalid audit partition name: %', p_part_name USING ERRCODE = '22023';
                END IF;
                v_upper_bound := (to_date(substring(p_part_name from 15), 'YYYY_MM') + interval '1 month')::timestamptz;

                IF v_upper_bound >= clock_timestamp() - p_pitr_window THEN
                    RAISE EXCEPTION 'S12 PITR window not elapsed for partition %', p_part_name USING ERRCODE = '55000';
                END IF;

                IF to_regclass('public.tenant_binding') IS NOT NULL AND EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'public.tenant_binding'::regclass AND attname = 'legal_hold_active' AND NOT attisdropped
                ) THEN
                    EXECUTE 'SELECT COALESCE(bool_or(legal_hold_active), false) FROM public.tenant_binding' INTO v_tenant_hold;
                    IF v_tenant_hold THEN
                        RAISE EXCEPTION 'S12 tenant legal_hold_active blocks partition detach' USING ERRCODE = '55000';
                    END IF;
                END IF;

                SELECT count(*) INTO v_audit_holds
                FROM audit.legal_holds
                WHERE status = 'active' AND (partition_name IS NULL OR partition_name = p_part_name);
                IF v_audit_holds > 0 THEN
                    RAISE EXCEPTION 'S12 active audit.legal_holds block detach of %', p_part_name USING ERRCODE = '55000';
                END IF;

                IF p_require_manifest THEN
                    SELECT EXISTS (SELECT 1 FROM audit.sys_audit_archive_manifest WHERE partition_name = p_part_name) INTO v_prepared;
                ELSE
                    SELECT (
                        EXISTS (SELECT 1 FROM audit.sys_audit_archive_intents WHERE partition_name = p_part_name)
                        OR EXISTS (SELECT 1 FROM audit.sys_audit_archive_manifest WHERE partition_name = p_part_name)
                    ) INTO v_prepared;
                END IF;
                IF NOT v_prepared THEN
                    RAISE EXCEPTION 'S12 archive intent or manifest missing for %', p_part_name USING ERRCODE = '55000';
                END IF;

                RETURN true;
            END $$;
            REVOKE ALL ON FUNCTION audit.assert_partition_detachable_v1(text, interval, boolean) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.assert_partition_detachable_v1(text, interval, boolean) TO feed_owner, feed_migrator, feed_maintenance;

            CREATE OR REPLACE FUNCTION audit.verify_worm_v1_posture()
                RETURNS TABLE(check_name text, passed boolean, detail text)
                LANGUAGE sql STABLE SECURITY DEFINER
                SET search_path = pg_catalog, audit, ext, pg_temp AS $$
                SELECT 'sys_audit_log_maintain_for_feed_maintenance'::text,
                       pg_catalog.has_table_privilege('feed_maintenance', 'audit.sys_audit_log'::regclass, 'MAINTAIN'),
                       'feed_maintenance must hold PG 19 MAINTAIN on audit.sys_audit_log'::text
                UNION ALL
                SELECT 'sys_audit_log_no_runtime_update_delete'::text,
                       NOT pg_catalog.has_table_privilege('feed_runtime', 'audit.sys_audit_log'::regclass, 'UPDATE, DELETE, TRUNCATE')
                           AND NOT pg_catalog.has_table_privilege('feed_worker', 'audit.sys_audit_log'::regclass, 'UPDATE, DELETE, TRUNCATE'),
                       'feed_runtime and feed_worker must have zero UPDATE/DELETE/TRUNCATE privileges'::text
                UNION ALL
                SELECT 'security_definer_search_path_pinned'::text,
                       (
                           SELECT count(*) = 3
                           FROM pg_catalog.pg_proc p
                           JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                           WHERE n.nspname = 'audit'
                             AND p.proname IN ('reject_audit_mutation', 'ensure_partition_v1', 'assert_partition_detachable_v1')
                             AND p.prosecdef
                             AND array_to_string(p.proconfig, ',') LIKE '%search_path=pg_catalog, audit, ext, pg_temp%'
                       ),
                       'Audit WORM SECURITY DEFINER functions must pin search_path'::text;
            $$;
            REVOKE ALL ON FUNCTION audit.verify_worm_v1_posture() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.verify_worm_v1_posture() TO feed_owner, feed_migrator, feed_maintenance, feed_runtime, feed_worker;
            SQL);

        $wire = new WireCommandStore('audit', 'sys_audit_wire_commands', false);
        DB::unprepared($wire->schemaSql('flexcrm.account_id'));
        (new AuditPolicies())->install();
        DB::statement('GRANT MAINTAIN ON TABLE audit.sys_audit_log TO feed_maintenance');
        $partitions = new PgAuditPartitions(DB::connection());
        $partitions->createUpcoming();
    }
}
