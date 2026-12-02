<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Wire\Server\WireCommandStore;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Installs the canonical PostgreSQL 19 `audit` schema (`ADR-N34`, `S07`, `S08`, `S09`, `S12`):
 * - All objects owned strictly by `feed_owner` (33-role cluster model, zero legacy cell roles).
 * - WORM `audit.sys_audit_log` with `SECURITY DEFINER` `audit.prevent_worm_mutation_v1()` (`SQLSTATE 55000`).
 * - `audit.ensure_partition_v1(date)` and `audit.assert_partition_detachable_v1(text, interval)` (`SECURITY DEFINER`).
 * - PG 19 `GRANT MAINTAIN` to `feed_maintenance` without ownership transfer.
 * - Strictly 4 command-specific InitPlan RLS policies + 1 `FOR ALL TO feed_maintenance` per table, 0 `TO PUBLIC`.
 */
final class AuditSchema
{
    private const string SERVICE_ROLES = 'feed_runtime, feed_worker';
    private const string RUNTIME_ROLE = 'feed_runtime';
    private const string WORKER_ROLE = 'feed_worker';
    private const string MAINTENANCE_ROLE = 'feed_maintenance';

    private const string ACCOUNT_SET = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
    private const string ACCOUNT_EQ = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)";
    private const string ACTOR_SET = "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.actor_user_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), ''))::uuid) IS NOT NULL";
    private const string ROLE_SET = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL";
    private const string COMPANY_ACTIVE = "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)";
    private const string VISIBLE = "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]";
    private const string MODE = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), ''))";
    private const string DENY = "false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";

    public function install(?ConnectionInterface $db = null): void
    {
        $conn = $db ?? DB::connection();

        if ((int) $conn->scalar('SHOW server_version_num') < 190000) {
            throw new RuntimeException('EventsAudit requires PostgreSQL 19.');
        }

        $conn->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS audit AUTHORIZATION feed_owner;
            REVOKE ALL ON SCHEMA audit FROM PUBLIC;
            GRANT USAGE ON SCHEMA audit TO feed_runtime, feed_worker, feed_maintenance, flexcrm_archiver, flexcrm_replicator;

            CREATE TABLE audit.sys_audit_log (
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                seq bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                tx_id xid8 NOT NULL DEFAULT pg_catalog.pg_current_xact_id(),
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
                tx_id xid8 NOT NULL DEFAULT pg_catalog.pg_current_xact_id(),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX ON audit.sys_audit_outbox_pending (account_id, tx_id, event_id);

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
                sealed_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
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
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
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
                archived_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );

            CREATE TABLE audit.sys_erasure_certificates (
                certificate_id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                subject_hash_sha256 bytea NOT NULL CHECK (octet_length(subject_hash_sha256) = 32),
                legal_basis text NOT NULL,
                erasure_method text NOT NULL,
                affected_categories text[] NOT NULL,
                operator_identity_id uuid NOT NULL,
                merkle_anchor_seq bigint NOT NULL REFERENCES audit.audit_merkle_roots,
                retain_until timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp() + interval '3 years',
                erased_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX ON audit.sys_erasure_certificates (company_id, erased_at DESC);

            CREATE TABLE audit.legal_holds (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NULL,
                reason text NOT NULL CHECK (btrim(reason) <> ''),
                placed_by_user_id uuid NOT NULL,
                placed_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                released_by_user_id uuid NULL,
                released_at timestamptz(6) NULL,
                release_reason text NULL,
                CHECK ((released_at IS NULL AND released_by_user_id IS NULL AND release_reason IS NULL)
                    OR (released_at IS NOT NULL AND released_by_user_id IS NOT NULL AND btrim(release_reason) <> '')),
                CHECK (released_by_user_id IS NULL OR released_by_user_id <> placed_by_user_id)
            );
            CREATE INDEX ON audit.legal_holds (company_id, placed_at DESC) WHERE released_at IS NULL;
            CREATE INDEX ON audit.legal_holds (account_id, placed_at DESC) WHERE released_at IS NULL;

            CREATE OR REPLACE FUNCTION audit.prevent_worm_mutation_v1() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, audit, pg_temp AS $$
            BEGIN
                RAISE EXCEPTION 'Audit history is WORM append-only' USING ERRCODE = '55000';
            END $$;
            REVOKE ALL ON FUNCTION audit.prevent_worm_mutation_v1() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.prevent_worm_mutation_v1() TO feed_runtime, feed_worker, feed_maintenance, feed_migrator;

            CREATE OR REPLACE FUNCTION audit.reject_audit_mutation() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, audit, pg_temp AS $$
            BEGIN
                RAISE EXCEPTION 'Audit history is WORM append-only' USING ERRCODE = '55000';
            END $$;
            REVOKE ALL ON FUNCTION audit.reject_audit_mutation() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.reject_audit_mutation() TO feed_runtime, feed_worker, feed_maintenance, feed_migrator;

            CREATE TRIGGER trg_sys_audit_log_worm BEFORE UPDATE OR DELETE ON audit.sys_audit_log
                FOR EACH ROW EXECUTE FUNCTION audit.prevent_worm_mutation_v1();
            CREATE TRIGGER trg_sys_audit_log_worm_stmt BEFORE UPDATE OR DELETE ON audit.sys_audit_log
                FOR EACH STATEMENT EXECUTE FUNCTION audit.prevent_worm_mutation_v1();
            CREATE TRIGGER trg_sys_audit_log_no_trunc BEFORE TRUNCATE ON audit.sys_audit_log
                FOR EACH STATEMENT EXECUTE FUNCTION audit.prevent_worm_mutation_v1();

            CREATE OR REPLACE FUNCTION audit.require_current_audit_month() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, audit, pg_temp AS $$
            BEGIN
                IF (current_user IN ('feed_runtime', 'feed_worker')) AND
                    (NEW.created_at IS NULL OR date_trunc('month', NEW.created_at, 'UTC')
                        <> date_trunc('month', pg_catalog.clock_timestamp(), 'UTC')
                     OR NEW.tx_id IS DISTINCT FROM pg_catalog.pg_current_xact_id()) THEN
                    RAISE EXCEPTION 'Audit inserts require the current transaction and UTC month'
                        USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION audit.require_current_audit_month() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.require_current_audit_month() TO feed_runtime, feed_worker, feed_maintenance, feed_migrator;
            CREATE TRIGGER trg_sys_audit_log_insert BEFORE INSERT ON audit.sys_audit_log
                FOR EACH ROW EXECUTE FUNCTION audit.require_current_audit_month();

            CREATE OR REPLACE FUNCTION audit.ensure_partition_v1(p_month date) RETURNS text
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, audit, pg_temp AS $$
            DECLARE
                v_month_start date;
                v_from timestamptz;
                v_to timestamptz;
                v_part text;
                v_chk text;
                v_rel regclass;
            BEGIN
                IF p_month IS NULL THEN
                    RAISE EXCEPTION 'Audit partition month must not be null'
                        USING ERRCODE = '55000';
                END IF;

                v_month_start := pg_catalog.make_date(
                    EXTRACT(YEAR FROM p_month)::integer,
                    EXTRACT(MONTH FROM p_month)::integer,
                    1
                );
                v_from := v_month_start::timestamp AT TIME ZONE 'UTC';
                v_to := ((v_month_start + interval '1 month')::date)::timestamp AT TIME ZONE 'UTC';
                v_part := 'sys_audit_log_p' || pg_catalog.to_char(v_month_start, 'YYYY_MM');
                v_chk := 'chk_' || v_part || '_bounds';

                IF NOT pg_catalog.pg_try_advisory_xact_lock(
                    pg_catalog.hashtextextended('audit:ensure_partition:' || v_part, 6401)
                ) THEN
                    RAISE EXCEPTION 'Audit partition creation already in progress for %', v_part
                        USING ERRCODE = '55P03';
                END IF;

                v_rel := pg_catalog.to_regclass('audit.' || v_part);
                IF v_rel IS NOT NULL THEN
                    IF EXISTS (
                        SELECT 1 FROM pg_catalog.pg_inherits
                         WHERE inhrelid = v_rel AND inhparent = 'audit.sys_audit_log'::regclass
                    ) THEN
                        RETURN v_part;
                    END IF;
                    RAISE EXCEPTION 'Relation audit.% exists outside audit.sys_audit_log hierarchy', v_part
                        USING ERRCODE = '55000';
                END IF;

                EXECUTE pg_catalog.format(
                    'CREATE TABLE audit.%I (LIKE audit.sys_audit_log INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING INDEXES)',
                    v_part
                );
                EXECUTE pg_catalog.format(
                    'ALTER TABLE audit.%I ADD CONSTRAINT %I CHECK (created_at >= %L AND created_at < %L)',
                    v_part, v_chk, v_from, v_to
                );
                EXECUTE pg_catalog.format('ALTER TABLE audit.%I ENABLE ROW LEVEL SECURITY', v_part);
                EXECUTE pg_catalog.format('ALTER TABLE audit.%I FORCE ROW LEVEL SECURITY', v_part);
                EXECUTE pg_catalog.format('REVOKE ALL ON TABLE audit.%I FROM PUBLIC, feed_runtime, feed_worker', v_part);
                EXECUTE pg_catalog.format('GRANT SELECT, MAINTAIN ON TABLE audit.%I TO feed_maintenance', v_part);
                EXECUTE pg_catalog.format('GRANT SELECT ON TABLE audit.%I TO flexcrm_archiver, flexcrm_replicator', v_part);

                EXECUTE pg_catalog.format(
                    'CREATE POLICY %I ON audit.%I AS PERMISSIVE FOR SELECT TO feed_runtime, feed_worker USING (false AND (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.account_id'', true), '''')::uuid) IS NOT NULL)',
                    v_part || '_select', v_part
                );
                EXECUTE pg_catalog.format(
                    'CREATE POLICY %I ON audit.%I AS PERMISSIVE FOR INSERT TO feed_runtime, feed_worker WITH CHECK (false AND (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.account_id'', true), '''')::uuid) IS NOT NULL)',
                    v_part || '_insert', v_part
                );
                EXECUTE pg_catalog.format(
                    'CREATE POLICY %I ON audit.%I AS PERMISSIVE FOR UPDATE TO feed_runtime, feed_worker USING (false AND (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.account_id'', true), '''')::uuid) IS NOT NULL) WITH CHECK (false AND (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.account_id'', true), '''')::uuid) IS NOT NULL)',
                    v_part || '_update', v_part
                );
                EXECUTE pg_catalog.format(
                    'CREATE POLICY %I ON audit.%I AS PERMISSIVE FOR DELETE TO feed_runtime, feed_worker USING (false AND (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.account_id'', true), '''')::uuid) IS NOT NULL)',
                    v_part || '_delete', v_part
                );
                EXECUTE pg_catalog.format(
                    'CREATE POLICY %I ON audit.%I AS PERMISSIVE FOR ALL TO feed_maintenance USING (true) WITH CHECK (true)',
                    v_part || '_maint', v_part
                );

                EXECUTE pg_catalog.format(
                    'CREATE TRIGGER trg_sys_audit_log_worm_stmt BEFORE UPDATE OR DELETE ON audit.%I FOR EACH STATEMENT EXECUTE FUNCTION audit.prevent_worm_mutation_v1()',
                    v_part
                );
                EXECUTE pg_catalog.format(
                    'CREATE TRIGGER trg_sys_audit_log_no_trunc BEFORE TRUNCATE ON audit.%I FOR EACH STATEMENT EXECUTE FUNCTION audit.prevent_worm_mutation_v1()',
                    v_part
                );

                EXECUTE pg_catalog.format(
                    'ALTER TABLE audit.sys_audit_log ATTACH PARTITION audit.%I FOR VALUES FROM (%L) TO (%L)',
                    v_part, v_from, v_to
                );
                EXECUTE pg_catalog.format('ALTER TABLE audit.%I DROP CONSTRAINT %I', v_part, v_chk);

                RETURN v_part;
            END $$;
            REVOKE ALL ON FUNCTION audit.ensure_partition_v1(date) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.ensure_partition_v1(date) TO feed_maintenance, feed_migrator;

            CREATE OR REPLACE FUNCTION audit.assert_partition_detachable_v1(
                p_part_name text,
                p_pitr_window interval DEFAULT interval '35 days'
            ) RETURNS boolean
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, audit, pg_temp AS $$
            DECLARE
                v_bound_expr text;
                v_bound_matches text[];
                v_upper_bound timestamptz;
                v_cutoff timestamptz;
                v_rel regclass;
                v_has_legal_hold_col boolean;
                v_tenant_hold boolean := false;
                v_audit_hold boolean := false;
            BEGIN
                IF p_pitr_window IS NULL OR p_pitr_window < interval '0' THEN
                    RAISE EXCEPTION 'Invalid PITR window: %', coalesce(p_pitr_window::text, '<null>')
                        USING ERRCODE = '55000';
                END IF;

                IF p_part_name IS NULL OR p_part_name !~ '^sys_audit_log_p?([0-9]{4})_([0-9]{2})$' THEN
                    RAISE EXCEPTION 'Invalid audit partition name: %', coalesce(p_part_name, '<null>')
                        USING ERRCODE = '55000';
                END IF;

                v_rel := pg_catalog.to_regclass('audit.' || p_part_name);
                IF v_rel IS NULL OR NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_inherits
                     WHERE inhrelid = v_rel
                       AND inhparent = 'audit.sys_audit_log'::regclass
                       AND NOT inhdetachpending
                ) THEN
                    RAISE EXCEPTION 'Audit partition % is not attached to audit.sys_audit_log', p_part_name
                        USING ERRCODE = '55000';
                END IF;

                SELECT pg_catalog.pg_get_expr(c.relpartbound, c.oid)
                  INTO v_bound_expr
                  FROM pg_catalog.pg_class c
                 WHERE c.oid = v_rel;

                v_bound_matches := pg_catalog.regexp_match(
                    v_bound_expr,
                    '^FOR VALUES FROM \((?:''[^'']+''|MINVALUE)\) TO \(''([^'']+)''\)$'
                );
                IF v_bound_matches IS NULL THEN
                    RAISE EXCEPTION 'Audit partition % has invalid or unbounded range bound: %',
                        p_part_name, coalesce(v_bound_expr, '<null>')
                        USING ERRCODE = '55000';
                END IF;

                v_upper_bound := v_bound_matches[1]::timestamptz;
                v_cutoff := ((pg_catalog.clock_timestamp() AT TIME ZONE 'UTC') - p_pitr_window) AT TIME ZONE 'UTC';

                IF v_upper_bound >= v_cutoff THEN
                    RAISE EXCEPTION 'Audit partition % upper bound % is within PITR window %',
                        p_part_name, v_upper_bound, p_pitr_window
                        USING ERRCODE = '55000';
                END IF;

                IF pg_catalog.to_regclass('public.tenant_binding') IS NOT NULL THEN
                    SELECT EXISTS (
                        SELECT 1 FROM pg_catalog.pg_attribute
                         WHERE attrelid = 'public.tenant_binding'::regclass
                           AND attname = 'legal_hold_active'
                           AND NOT attisdropped
                    ) INTO v_has_legal_hold_col;

                    IF v_has_legal_hold_col THEN
                        EXECUTE 'SELECT EXISTS (SELECT 1 FROM public.tenant_binding WHERE legal_hold_active = true)'
                            INTO v_tenant_hold;
                        IF v_tenant_hold THEN
                            RAISE EXCEPTION 'Tenant legal hold is active; audit partition % cannot be detached', p_part_name
                                USING ERRCODE = '55000';
                        END IF;
                    END IF;
                END IF;

                PERFORM pg_catalog.set_config('audit.detach_guard', '1', true);
                v_audit_hold := EXISTS (SELECT 1 FROM audit.legal_holds WHERE released_at IS NULL);
                PERFORM pg_catalog.set_config('audit.detach_guard', '', true);
                IF v_audit_hold THEN
                    RAISE EXCEPTION 'Active audit legal hold blocks detaching partition %', p_part_name
                        USING ERRCODE = '55000';
                END IF;

                RETURN true;
            END $$;
            REVOKE ALL ON FUNCTION audit.assert_partition_detachable_v1(text, interval) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.assert_partition_detachable_v1(text, interval) TO feed_maintenance, feed_migrator;
            SQL);

        $wire = new WireCommandStore('audit', 'sys_audit_wire_commands', false);
        $wireSql = (string) preg_replace(
            '/\bCREATE\s+POLICY\s+wire_account_isolation\b.*?;/is',
            '',
            $wire->schemaSql('flexcrm.account_id'),
        );
        $conn->unprepared($wireSql);

        $this->installPoliciesAndGrants($conn);

        for ($offset = 0; $offset <= 3; $offset++) {
            $conn->selectOne(
                "SELECT audit.ensure_partition_v1((date_trunc('month', pg_catalog.clock_timestamp() AT TIME ZONE 'UTC') + make_interval(months => ?))::date)",
                [$offset],
            );
        }
    }

    private function installPoliciesAndGrants(ConnectionInterface $conn): void
    {
        $system = self::ACCOUNT_SET.' AND '.self::MODE." = 'system'";
        $identity = self::ACCOUNT_SET.' AND '.self::ACTOR_SET.' AND '.self::ROLE_SET;
        $holding = 'company_id IS NULL AND '.self::MODE." = 'holding_all'";
        $visible = '(company_id = ANY ('.self::VISIBLE.') OR ('.$holding.'))';
        $active = '(company_id = '.self::COMPANY_ACTIVE.' AND company_id = ANY ('.self::VISIBLE.') OR ('.$holding.'))';

        $scopedRead = "({$identity} AND {$visible}) OR (current_user = 'feed_worker' AND {$system})";
        $scopedInsert = "({$identity} AND {$active}) OR (current_user = 'feed_worker' AND {$system} AND company_id IS NOT DISTINCT FROM ".self::COMPANY_ACTIVE.')';
        $receiptRead = "({$identity} AND {$active}) OR (current_user = 'feed_worker' AND {$system} AND company_id IS NOT DISTINCT FROM ".self::COMPANY_ACTIVE.')';
        $merkleRootsRead = "({$identity} AND EXISTS (SELECT 1 FROM audit.audit_merkle_members m WHERE m.seal_seq = audit_merkle_roots.seal_seq)) OR (current_user = 'feed_worker' AND {$system})";
        $workerOnly = "current_user = 'feed_worker' AND {$system}";

        $specs = [
            'sys_audit_log' => [
                'grants' => [
                    self::SERVICE_ROLES => 'SELECT, INSERT',
                    self::MAINTENANCE_ROLE => 'SELECT, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, $scopedRead],
                'insert' => [self::SERVICE_ROLES, $scopedInsert],
                'update' => [self::SERVICE_ROLES, self::DENY, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'sys_audit_append_receipts' => [
                'grants' => [
                    self::SERVICE_ROLES => 'SELECT, INSERT',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, $receiptRead],
                'insert' => [self::SERVICE_ROLES, $scopedInsert],
                'update' => [self::SERVICE_ROLES, self::DENY, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'sys_audit_encryption_intents' => [
                'grants' => [
                    self::SERVICE_ROLES => 'SELECT, INSERT',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, $receiptRead],
                'insert' => [self::SERVICE_ROLES, $scopedInsert],
                'update' => [self::SERVICE_ROLES, self::DENY, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'audit_merkle_roots' => [
                'grants' => [
                    self::RUNTIME_ROLE => 'SELECT',
                    self::WORKER_ROLE => 'SELECT, INSERT',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, $merkleRootsRead],
                'insert' => [self::WORKER_ROLE, $workerOnly],
                'update' => [self::SERVICE_ROLES, self::DENY, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'audit_merkle_members' => [
                'grants' => [
                    self::RUNTIME_ROLE => 'SELECT',
                    self::WORKER_ROLE => 'SELECT, INSERT',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, $scopedRead],
                'insert' => [self::WORKER_ROLE, $workerOnly],
                'update' => [self::SERVICE_ROLES, self::DENY, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'sys_audit_seal_intent' => [
                'grants' => [
                    self::WORKER_ROLE => 'SELECT, INSERT, UPDATE (signature), DELETE',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, UPDATE, DELETE, MAINTAIN',
                ],
                'select' => [self::WORKER_ROLE, $workerOnly],
                'insert' => [self::WORKER_ROLE, $workerOnly],
                'update' => [self::WORKER_ROLE, $workerOnly, $workerOnly],
                'delete' => [self::WORKER_ROLE, $workerOnly],
            ],
            'sys_audit_archive_intents' => [
                'grants' => [
                    self::WORKER_ROLE => 'SELECT, INSERT',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, MAINTAIN',
                ],
                'select' => [self::WORKER_ROLE, $workerOnly],
                'insert' => [self::WORKER_ROLE, $workerOnly],
                'update' => [self::SERVICE_ROLES, self::DENY, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'sys_audit_archive_manifest' => [
                'grants' => [
                    self::RUNTIME_ROLE => 'SELECT',
                    self::WORKER_ROLE => 'SELECT, INSERT',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, $workerOnly],
                'insert' => [self::WORKER_ROLE, $workerOnly],
                'update' => [self::SERVICE_ROLES, self::DENY, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'sys_erasure_certificates' => [
                'grants' => [
                    self::SERVICE_ROLES => 'SELECT, INSERT',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, $scopedRead],
                'insert' => [self::SERVICE_ROLES, $scopedInsert],
                'update' => [self::SERVICE_ROLES, self::DENY, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'legal_holds' => [
                'grants' => [
                    self::SERVICE_ROLES => 'SELECT, INSERT, UPDATE',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, UPDATE, DELETE, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, self::ACCOUNT_EQ],
                'insert' => [self::SERVICE_ROLES, self::ACCOUNT_EQ],
                'update' => [self::SERVICE_ROLES, self::ACCOUNT_EQ, self::ACCOUNT_EQ],
                'delete' => [self::SERVICE_ROLES, self::DENY],
                'extra_policies' => [
                    "CREATE POLICY legal_holds_owner_select ON audit.legal_holds AS PERMISSIVE FOR SELECT TO feed_owner USING (released_at IS NULL AND (SELECT pg_catalog.current_setting('audit.detach_guard', true)) = '1');",
                ],
            ],
            'sys_audit_outbox_pending' => [
                'grants' => [
                    self::RUNTIME_ROLE => 'SELECT, INSERT',
                    self::WORKER_ROLE => 'SELECT, INSERT, UPDATE (event_id), DELETE',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, UPDATE, DELETE, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, self::ACCOUNT_EQ],
                'insert' => [self::SERVICE_ROLES, self::ACCOUNT_EQ],
                'update' => [self::WORKER_ROLE, self::ACCOUNT_EQ.' AND '.self::MODE." = 'system'", self::DENY],
                'delete' => [self::WORKER_ROLE, self::ACCOUNT_EQ.' AND '.self::MODE." = 'system'"],
            ],
            'sys_audit_transport_state' => [
                'grants' => [
                    self::RUNTIME_ROLE => 'SELECT',
                    self::WORKER_ROLE => 'SELECT, INSERT, UPDATE',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, UPDATE, DELETE, MAINTAIN',
                ],
                'select' => [self::SERVICE_ROLES, self::ACCOUNT_EQ],
                'insert' => [self::WORKER_ROLE, self::ACCOUNT_EQ.' AND '.self::MODE." = 'system'"],
                'update' => [self::WORKER_ROLE, self::ACCOUNT_EQ.' AND '.self::MODE." = 'system'", self::ACCOUNT_EQ.' AND '.self::MODE." = 'system'"],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
            'sys_audit_wire_commands' => [
                'grants' => [
                    self::RUNTIME_ROLE => 'SELECT, INSERT, UPDATE (idempotency_key)',
                    self::MAINTENANCE_ROLE => 'SELECT, INSERT, UPDATE, DELETE, MAINTAIN',
                ],
                'select' => [self::RUNTIME_ROLE, self::ACCOUNT_EQ],
                'insert' => [self::RUNTIME_ROLE, self::ACCOUNT_EQ],
                'update' => [self::RUNTIME_ROLE, self::ACCOUNT_EQ, self::DENY],
                'delete' => [self::SERVICE_ROLES, self::DENY],
            ],
        ];

        foreach ($specs as $table => $spec) {
            $qualified = 'audit.'.$table;
            $sql = "ALTER TABLE {$qualified} ENABLE ROW LEVEL SECURITY;\n"
                ."ALTER TABLE {$qualified} FORCE ROW LEVEL SECURITY;\n"
                ."REVOKE ALL ON TABLE {$qualified} FROM PUBLIC, ".self::SERVICE_ROLES.', '.self::MAINTENANCE_ROLE.";\n";

            foreach ($spec['grants'] as $roles => $privs) {
                $sql .= "GRANT {$privs} ON TABLE {$qualified} TO {$roles};\n";
            }
            $sql .= "GRANT SELECT ON TABLE {$qualified} TO flexcrm_archiver, flexcrm_replicator;\n";

            [$selRoles, $selPred] = $spec['select'];
            [$insRoles, $insPred] = $spec['insert'];
            [$updRoles, $updUsing, $updCheck] = $spec['update'];
            [$delRoles, $delPred] = $spec['delete'];

            $sql .= "CREATE POLICY {$table}_select ON {$qualified} AS PERMISSIVE FOR SELECT TO {$selRoles} USING ({$selPred});\n";
            $sql .= "CREATE POLICY {$table}_insert ON {$qualified} AS PERMISSIVE FOR INSERT TO {$insRoles} WITH CHECK ({$insPred});\n";
            $sql .= "CREATE POLICY {$table}_update ON {$qualified} AS PERMISSIVE FOR UPDATE TO {$updRoles} USING ({$updUsing}) WITH CHECK ({$updCheck});\n";
            $sql .= "CREATE POLICY {$table}_delete ON {$qualified} AS PERMISSIVE FOR DELETE TO {$delRoles} USING ({$delPred});\n";
            foreach ($spec['extra_policies'] ?? [] as $extraPolicy) {
                $sql .= $extraPolicy."\n";
            }
            $sql .= "CREATE POLICY {$table}_maint ON {$qualified} AS PERMISSIVE FOR ALL TO ".self::MAINTENANCE_ROLE." USING (true) WITH CHECK (true);\n";

            $conn->unprepared($sql);
        }

        $conn->unprepared(<<<'SQL'
            GRANT USAGE ON SEQUENCE audit.sys_audit_log_seq_seq TO feed_runtime, feed_worker, feed_maintenance;
            GRANT USAGE ON SEQUENCE audit.audit_merkle_roots_seal_seq_seq TO feed_worker, feed_maintenance;
            SQL);
    }
}
