<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array QUOTA_READ_TABLES = [
        'trf_decision_snapshots', 'trf_pool_bindings', 'trf_pool_binding_pools', 'trf_grants', 'trf_binding_windows',
        'trf_consents', 'trf_consent_windows', 'trf_reservations', 'trf_reservation_parts', 'trf_window_work',
        'trf_usage_revisions', 'trf_usage_allocations', 'trf_outbox_sequences', 'trf_outbox', 'trf_grant_freezes',
    ];

    private const array QUOTA_INSERT_TABLES = [
        'trf_decision_snapshots', 'trf_binding_windows', 'trf_consent_windows', 'trf_reservations',
        'trf_reservation_parts', 'trf_window_work', 'trf_usage_revisions', 'trf_usage_allocations',
        'trf_outbox_sequences', 'trf_outbox', 'trf_stream_windows', 'trf_window_series',
    ];

    private const array QUOTA_UPDATE_COLUMNS = [
        'trf_pool_balances' => 'held, expired',
        'trf_grants' => 'held, used, expired',
        'trf_binding_windows' => 'held, used',
        'trf_consent_windows' => 'held, used, cap_minor',
        'trf_reservations' => 'dispatch_attempt, lease_until, state_version, state, fence',
        'trf_stream_windows' => 'series_revision_digest',
        'trf_outbox_sequences' => 'out_through',
    ];

    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $this->enter($db);
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai_metering AUTHORIZATION cp_owner;
            REVOKE ALL ON SCHEMA ai_metering FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai_metering TO cp_runtime, cp_worker, flexcrm_archiver, flexcrm_replicator;
            CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;

            CREATE TABLE ai_metering.cllm_rate_cards (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                provider_model_key text NOT NULL,
                valid_period tstzrange NOT NULL CHECK (NOT isempty(valid_period)
                    AND NOT lower_inf(valid_period) AND NOT upper_inf(valid_period)
                    AND isfinite(lower(valid_period)) AND isfinite(upper(valid_period))
                    AND lower_inc(valid_period) AND NOT upper_inc(valid_period)),
                input_micros_per_1m bigint NOT NULL CHECK (input_micros_per_1m >= 0),
                output_micros_per_1m bigint NOT NULL CHECK (output_micros_per_1m >= 0),
                reasoning_micros_per_1m bigint NOT NULL CHECK (reasoning_micros_per_1m >= 0),
                payload_jcs text NOT NULL,
                ed25519_sig char(128) NOT NULL CHECK (ed25519_sig ~ '^[0-9a-f]{128}$'),
                signing_key_id text NOT NULL,
                EXCLUDE USING gist (provider_model_key WITH =, valid_period WITH &&)
            );

            CREATE TABLE ai_metering.cllm_metering_records (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                incarnation varchar(128) NOT NULL CHECK (incarnation <> ''),
                attempt_key varchar(96) NOT NULL UNIQUE,
                tariffler_reservation_id uuid UNIQUE,
                state text NOT NULL CHECK (state IN ('reserve_pending', 'reserve_denied', 'reserved',
                    'dispatching', 'settle_pending', 'overdraft_pending', 'release_pending', 'refund_pending',
                    'settled', 'settled_conservative', 'reconciled_overdraft', 'unknown',
                    'abandoned_unknown', 'platform_absorbed', 'released')),
                cogs_usd numeric(30,8) NOT NULL DEFAULT 0 CHECK (cogs_usd >= 0 AND cogs_usd < 'Infinity'::numeric),
                billable_credits_minor numeric(38,0) NOT NULL DEFAULT 0 CHECK (billable_credits_minor BETWEEN 0 AND 1e28),
                prompt_tokens bigint NOT NULL DEFAULT 0 CHECK (prompt_tokens >= 0),
                completion_tokens bigint NOT NULL DEFAULT 0 CHECK (completion_tokens >= 0),
                reasoning_tokens bigint NOT NULL DEFAULT 0 CHECK (reasoning_tokens >= 0),
                pinned_receipt_sha256 char(64) CHECK (pinned_receipt_sha256 ~ '^[0-9a-f]{64}$'),
                dispatch_fence bigint NOT NULL DEFAULT 1 CHECK (dispatch_fence > 0),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE FUNCTION ai_metering.cllm_metering_records_enforce_transitions() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, ai_metering, pg_temp AS $fsm$
            BEGIN
                IF OLD.state IN ('reserve_denied', 'settled', 'settled_conservative',
                        'reconciled_overdraft', 'platform_absorbed', 'released')
                    OR ROW(NEW.id, NEW.account_id, NEW.company_id, NEW.incarnation, NEW.attempt_key, NEW.created_at)
                        IS DISTINCT FROM ROW(OLD.id, OLD.account_id, OLD.company_id, OLD.incarnation, OLD.attempt_key, OLD.created_at)
                    OR (OLD.tariffler_reservation_id IS NOT NULL AND NEW.tariffler_reservation_id IS DISTINCT FROM OLD.tariffler_reservation_id)
                    OR (OLD.pinned_receipt_sha256 IS NOT NULL AND NEW.pinned_receipt_sha256 IS DISTINCT FROM OLD.pinned_receipt_sha256)
                    OR NEW.dispatch_fence < OLD.dispatch_fence
                    OR NOT COALESCE(CASE OLD.state
                        WHEN 'reserve_pending' THEN NEW.state IN ('reserve_pending', 'reserved', 'reserve_denied')
                        WHEN 'reserved' THEN NEW.state IN ('reserved', 'dispatching', 'release_pending')
                        WHEN 'dispatching' THEN NEW.state IN ('dispatching', 'settle_pending', 'overdraft_pending', 'unknown')
                        WHEN 'settle_pending' THEN NEW.state IN ('settled', 'settled_conservative', 'unknown')
                        WHEN 'overdraft_pending' THEN NEW.state IN ('reconciled_overdraft', 'settled_conservative', 'unknown')
                        WHEN 'release_pending' THEN NEW.state IN ('released', 'unknown')
                        WHEN 'refund_pending' THEN NEW.state IN ('released', 'unknown')
                        WHEN 'unknown' THEN NEW.state IN ('unknown', 'settle_pending', 'overdraft_pending',
                            'release_pending', 'refund_pending', 'abandoned_unknown', 'platform_absorbed')
                        WHEN 'abandoned_unknown' THEN NEW.state IN ('settle_pending', 'overdraft_pending',
                            'release_pending', 'refund_pending', 'platform_absorbed')
                        ELSE false
                    END, false) THEN
                    RAISE EXCEPTION 'Illegal AI metering transition from % to %', OLD.state, NEW.state USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END
            $fsm$;
            CREATE TRIGGER cllm_metering_records_enforce_transitions BEFORE UPDATE ON ai_metering.cllm_metering_records
                FOR EACH ROW EXECUTE FUNCTION ai_metering.cllm_metering_records_enforce_transitions();
            REVOKE EXECUTE ON FUNCTION ai_metering.cllm_metering_records_enforce_transitions() FROM PUBLIC;

            CREATE TABLE ai_metering.cllm_external_effect_intents (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                metering_record_id uuid NOT NULL REFERENCES ai_metering.cllm_metering_records(id),
                effect_kind text NOT NULL CHECK (effect_kind IN ('reserve','dispatch','capture','overdraft','release','refund','renew')),
                external_effect_key varchar(96) NOT NULL UNIQUE,
                wire_effect_key char(64) UNIQUE CHECK (wire_effect_key ~ '^[0-9a-f]{64}$'),
                pending_credits_minor numeric(38,0) NOT NULL DEFAULT 0 CHECK (pending_credits_minor BETWEEN 0 AND 1e28),
                state text NOT NULL CHECK (state IN ('pending','submitting','succeeded','failed','unknown')),
                request_sha256 char(64) NOT NULL CHECK (request_sha256 ~ '^[0-9a-f]{64}$'),
                request_json jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(request_json) = 'object'),
                result_json jsonb,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (effect_kind <> 'renew' OR wire_effect_key IS NOT NULL)
            );
            CREATE UNIQUE INDEX cllm_single_effect_per_record
                ON ai_metering.cllm_external_effect_intents (metering_record_id, effect_kind) WHERE effect_kind <> 'renew';
            CREATE INDEX cllm_reserve_intent_budget_route
                ON ai_metering.cllm_external_effect_intents ((request_json->>'route_id'))
                WHERE effect_kind = 'reserve';

            CREATE TABLE ai_metering.cllm_policy_accounts (
                account_id uuid PRIMARY KEY,
                overdraft_enabled boolean NOT NULL DEFAULT false,
                max_unknown_in_flight smallint NOT NULL DEFAULT 5 CHECK (max_unknown_in_flight >= 0),
                open_unknown_count integer NOT NULL DEFAULT 0 CHECK (open_unknown_count >= 0),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE ai_metering.cllm_usage_receipts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                metering_record_id uuid NOT NULL UNIQUE REFERENCES ai_metering.cllm_metering_records(id),
                physical_call_id text NOT NULL UNIQUE,
                receipt_sha256 char(64) NOT NULL CHECK (receipt_sha256 ~ '^[0-9a-f]{64}$'),
                payload_json jsonb NOT NULL,
                recorded_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE ai_metering.cp_ai_budget_routes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid,
                tariffler_pool_id uuid NOT NULL,
                monthly_credit_cap numeric(38,0) CHECK (monthly_credit_cap BETWEEN 0 AND 1e28),
                is_active boolean NOT NULL DEFAULT true,
                UNIQUE NULLS NOT DISTINCT (account_id, company_id)
            );

            GRANT SELECT ON ALL TABLES IN SCHEMA ai_metering TO cp_runtime, cp_worker, flexcrm_archiver, flexcrm_replicator;
            GRANT INSERT, UPDATE ON ai_metering.cllm_metering_records, ai_metering.cllm_external_effect_intents,
                ai_metering.cllm_policy_accounts TO cp_runtime, cp_worker;
            GRANT INSERT ON ai_metering.cllm_usage_receipts TO cp_runtime, cp_worker;
            SQL);
        $this->quotaPrivileges($db, true);
        $db->unprepared('RESET ROLE');
    }

    private function quotaPrivileges(\Illuminate\Database\Connection $db, bool $grant): void
    {
        $verb = $grant ? 'GRANT' : 'REVOKE';
        $direction = $grant ? 'TO' : 'FROM';
        foreach (['SELECT' => self::QUOTA_READ_TABLES, 'INSERT' => self::QUOTA_INSERT_TABLES] as $privilege => $tables) {
            $qualified = 'entitlements.'.implode(', entitlements.', $tables);
            $db->unprepared("{$verb} {$privilege} ON {$qualified} {$direction} cp_runtime");
        }
        foreach (self::QUOTA_UPDATE_COLUMNS as $table => $columns) {
            $db->unprepared("{$verb} UPDATE ({$columns}) ON entitlements.{$table} {$direction} cp_runtime");
        }
    }

    private function enter(\Illuminate\Database\Connection $db): void
    {
        if (!$db->pretending() && ($db->transactionLevel() < 1 || $db->scalar(<<<'SQL'
            SELECT current_database() = ? AND session_user = 'cp_migrator'
                AND current_setting('server_version_num')::int / 10000 = 19
                AND to_regclass('public.tenant_binding') IS NULL
            SQL, [$db->getDatabaseName()], false) !== true)) {
            throw new RuntimeException('AI metering migrations require the PostgreSQL 19 control database and cp_migrator.');
        }
        $db->unprepared("SET LOCAL ROLE cp_owner; SET LOCAL search_path = ai_metering, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $db = DB::connection($this->getConnection());
        $this->enter($db);
        $this->quotaPrivileges($db, false);
        $db->unprepared(<<<'SQL'
            DROP TABLE ai_metering.cllm_usage_receipts, ai_metering.cllm_external_effect_intents,
                ai_metering.cllm_metering_records, ai_metering.cllm_policy_accounts,
                ai_metering.cp_ai_budget_routes, ai_metering.cllm_rate_cards;
            DROP FUNCTION ai_metering.cllm_metering_records_enforce_transitions();
            RESET ROLE;
            SQL);
    }
};
