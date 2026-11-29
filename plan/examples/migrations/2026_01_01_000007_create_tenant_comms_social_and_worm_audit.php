<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference Laravel 13.44+ Migration (Tenant DB `acc_<hex>` — Schemas `comms`, `social`, `audit`).
 *
 * Scope (`apps/comms-social`):
 *  - `comms.msg_entity_channels` (canonical 11-entity union: task, deal, request, lead, company,
 *    contact, document, post, ticket, work_order, vertical_record — `L2-33`; PG 19 `ON CONFLICT DO SELECT`).
 *  - `comms.msg_realtime_publish_intents` (`UNIQUE(source_event_id, recipient_id)`, payload <= 8192 B,
 *    FSM trigger enforcing `submitting -> uncertain` on crash/lease expiry — NEVER blind reset to `pending`).
 *  - `comms.msg_omnichannel_bindings` created BEFORE `comms.msg_omnichannel_delivery_log` with
 *    company-qualified composite FK (`L2-33`) + Layer-3 hard `CHECK` whisper barrier.
 *  - Host outbound webhooks (`comms.webhook_subscriptions`, `comms.webhook_deliveries`, `comms.webhook_dlq`)
 *    with 4-policy `ENABLE + FORCE RLS` (`L2-31`, `P6.6`).
 *  - `social.feed_post_meta` (Safety `#6` `CHECK (NOT requires_ack OR kind = 'announcement')`),
 *    `social.feed_stream_entries` (+ `SECURITY DEFINER` `social.search_feed_ids_v1()` returning `rank numeric`
 *    and intersecting authoritative `org_department_members` & `sck_group_members` — `L2-20`, `L2-39`),
 *    `social.feed_announcements_ack` (Safety `#6` & `#7`), and physically split anonymous polls
 *    `social.feed_poll_participation` (0 `option_id`) + `social.feed_poll_ballots` (`gen_random_uuid()`
 *    UUIDv4, 0 `user_id`, Safety `#5`, `k_anonymity_min >= 5`, option `position BETWEEN 1 AND 50` — `L2-34`).
 *  - Upstream `social.sck_*` posture is versioned by installed `SocKit` capability (`L2-32`): pre-`P0.6`
 *    keeps 0 RLS/triggers per `ReadinessCatalog.php:36`; post-`P0.6` sets `rls_mode => 'enforced'`.
 *  - `audit.sys_audit_log` (monthly range-partitioned WITHOUT `DEFAULT`, `xid8 tx_id`, `BRIN` on
 *    `(created_at, seq)` & `(tx_id)`, WORM `42501` triggers + `REVOKE UPDATE, DELETE, TRUNCATE`,
 *    `ENABLE + FORCE RLS` on parent + every child partition).
 *  - Command-specific policies with outer `::uuid[]` cast (`L2-01`, `L2-06`, `L2-19`) and privileged
 *    definer bootstrap (`L2-02`, `L2-37`).
 *
 * @see plan/specs/ddl/05-comms-social-audit.md
 * @see plan/decisions/06-comms-messenger-feed-audit.md (ADR-045..ADR-052)
 */
return new class extends Migration
{
    /** @var string|null */
    protected $connection = 'tenant_direct';

    public function up(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $db = DB::connection($conn);
        $bootstrapDb = config()->has('database.connections.tenant_bootstrap_admin')
            ? DB::connection('tenant_bootstrap_admin')
            : $db;
        $schema = Schema::connection($conn);

        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';

            CREATE SCHEMA IF NOT EXISTS comms  AUTHORIZATION comms_social_owner;
            CREATE SCHEMA IF NOT EXISTS social AUTHORIZATION comms_social_owner;
            CREATE SCHEMA IF NOT EXISTS audit  AUTHORIZATION comms_social_owner;

            REVOKE ALL ON SCHEMA comms, social, audit FROM PUBLIC;

            GRANT USAGE ON SCHEMA comms, social, audit
                TO comms_social_runtime, comms_social_worker, comms_social_maintenance, comms_social_migrator,
                   flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE ON SCHEMA social TO org_tree_reader;
        SQL);

        // =====================================================================
        // 1. Schema `comms`: Entity Discussions, Crash-Safe Reverb Intents & Whisper Barrier
        // =====================================================================

        // 1.1 comms.msg_entity_channels (canonical 11-entity union including work_order — L2-33)
        $schema->create('comms.msg_entity_channels', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->text('space_key')->default('entity_discussions');
            $table->text('entity_type');
            $table->uuid('entity_id');
            $table->uuid('chatom_channel_id')->unique('uq_msg_entity_channels_chatom');
            $table->bigInteger('acl_version')->default(1);
            $table->text('status')->default('active');
            $table->bigInteger('last_message_seq')->default(0);
            $table->bigInteger('active_msg_count')->default(0);
            $table->timestampTz('last_message_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(
                ['company_id', 'space_key', 'entity_type', 'entity_id'],
                'uq_msg_entity_channels_binding'
            );
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE comms.msg_entity_channels
                ADD CONSTRAINT chk_msg_entity_channels_space
                    CHECK (space_key = 'entity_discussions'),
                ADD CONSTRAINT chk_msg_entity_channels_entity_type
                    CHECK (entity_type IN (
                        'task', 'deal', 'request', 'lead', 'company',
                        'contact', 'document', 'post', 'ticket', 'work_order', 'vertical_record'
                    )),
                ADD CONSTRAINT chk_msg_entity_channels_status
                    CHECK (status IN ('active', 'archived', 'erased')),
                ADD CONSTRAINT chk_msg_entity_channels_counters
                    CHECK (acl_version >= 1 AND last_message_seq >= 0 AND active_msg_count >= 0);

            -- Fast-path lock-free lookup covering index
            CREATE INDEX idx_msg_entity_channels_fast_lookup
                ON comms.msg_entity_channels (company_id, entity_type, entity_id)
                INCLUDE (chatom_channel_id, acl_version, status, last_message_seq);
        SQL);

        // 1.2 comms.msg_entity_subscriptions (sparse unread badge index)
        $schema->create('comms.msg_entity_subscriptions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('chatom_channel_id');
            $table->uuid('user_id');
            $table->text('subscription_reason');
            $table->boolean('is_following')->default(true);
            $table->boolean('is_revoked')->default(false);
            $table->text('notification_level')->default('all');
            $table->uuid('last_read_message_id')->nullable();
            $table->bigInteger('last_read_seq')->default(0);
            $table->integer('unread_mentions_count')->default(0);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('chatom_channel_id', 'fk_msg_entity_subs_channel')
                ->references('chatom_channel_id')->on('comms.msg_entity_channels')->cascadeOnDelete();

            $table->unique(['company_id', 'chatom_channel_id', 'user_id'], 'uq_msg_entity_subs_triple');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE comms.msg_entity_subscriptions
                ADD CONSTRAINT chk_msg_entity_subs_reason
                    CHECK (subscription_reason IN ('creator', 'owner', 'assignee', 'watcher', 'participant', 'mention', 'manual')),
                ADD CONSTRAINT chk_msg_entity_subs_notif
                    CHECK (notification_level IN ('all', 'mentions_only', 'muted'));

            CREATE INDEX idx_msg_entity_subs_unread_badge
                ON comms.msg_entity_subscriptions (company_id, user_id)
                INCLUDE (chatom_channel_id, last_read_seq, unread_mentions_count, notification_level)
                WHERE is_following = true AND is_revoked = false;
        SQL);

        // 1.3 comms.msg_realtime_publish_intents (UNIQUE(source_event_id, recipient_id) + submitting->uncertain FSM)
        $schema->create('comms.msg_realtime_publish_intents', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('source_event_id');
            $table->uuid('recipient_id');
            $table->text('disposition')->default('deliver');
            $table->text('space_key');
            $table->uuid('chatom_channel_id')->nullable();
            $table->text('reverb_channel');
            $table->text('event_name');
            $table->bigInteger('acl_version')->nullable();
            $table->jsonb('payload')->default(DB::raw("'{}'::jsonb"));
            $table->text('status')->default('pending');
            $table->smallInteger('attempts')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at', 6)->nullable();
            $table->timestampTz('available_at', 6)->useCurrent();
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['source_event_id', 'recipient_id'], 'uq_msg_rt_intents_event_recipient');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE comms.msg_realtime_publish_intents
                ADD CONSTRAINT chk_msg_rt_intents_disposition
                    CHECK (disposition IN ('deliver', 'clear')),
                ADD CONSTRAINT chk_msg_rt_intents_space
                    CHECK (space_key IN ('messenger', 'entity_discussions', 'omnichannel', 'user_control')),
                ADD CONSTRAINT chk_msg_rt_intents_payload_size
                    CHECK (octet_length(payload::text) <= 8192),
                ADD CONSTRAINT chk_msg_rt_intents_status
                    CHECK (status IN ('pending', 'submitting', 'published', 'uncertain', 'expired_stale', 'dead_letter'));

            CREATE INDEX idx_msg_rt_intents_pending
                ON comms.msg_realtime_publish_intents (available_at ASC)
                WHERE status = 'pending';

            CREATE INDEX idx_msg_rt_intents_submitting_lease
                ON comms.msg_realtime_publish_intents (lease_expires_at ASC)
                WHERE status = 'submitting';

            -- Crash-safe Lease FSM Guard: expired `submitting` MUST transition to `uncertain` (NEVER `pending`)
            CREATE OR REPLACE FUNCTION comms.trg_msg_rt_intents_fsm()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF OLD.status = 'submitting' AND NEW.status = 'pending' THEN
                    RAISE EXCEPTION 'Invalid intent FSM transition submitting -> pending; must reconcile via uncertain'
                        USING ERRCODE = '23514';
                END IF;
                IF OLD.status IN ('published', 'expired_stale', 'dead_letter')
                   AND NEW.status IS DISTINCT FROM OLD.status
                THEN
                    RAISE EXCEPTION 'Terminal realtime intent status % is immutable', OLD.status
                        USING ERRCODE = '23514';
                END IF;
                NEW.updated_at := clock_timestamp();
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_msg_rt_intents_fsm_guard
                BEFORE UPDATE OF status ON comms.msg_realtime_publish_intents
                FOR EACH ROW
                EXECUTE FUNCTION comms.trg_msg_rt_intents_fsm();
        SQL);

        // 1.4 comms.msg_omnichannel_bindings (L2-33: created BEFORE delivery log with company-qualified PK target)
        $schema->create('comms.msg_omnichannel_bindings', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->text('space_key')->default('omnichannel');
            $table->uuid('chatom_channel_id')->unique('uq_msg_omni_bindings_chatom');
            $table->uuid('crm_conversation_id')->nullable()->unique('uq_msg_omni_bindings_crm_conv'); // Logical ref (V3)
            $table->text('provider');
            $table->uuid('connector_account_id');
            $table->text('external_thread_id');
            $table->text('external_sender_handle');
            $table->text('match_confidence')->default('none');
            $table->text('session_policy')->default('standard_24h');
            $table->timestampTz('customer_service_window_expires_at', 6)->nullable();
            $table->bigInteger('acl_version')->default(1);
            $table->text('status')->default('open');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_msg_omni_bindings_company_id');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE comms.msg_omnichannel_bindings
                ADD CONSTRAINT chk_msg_omni_bindings_space
                    CHECK (space_key = 'omnichannel'),
                ADD CONSTRAINT chk_msg_omni_bindings_provider
                    CHECK (provider IN ('telegram', 'whatsapp', 'email', 'telephony', 'webchat')),
                ADD CONSTRAINT chk_msg_omni_bindings_confidence
                    CHECK (match_confidence IN ('exact', 'fuzzy', 'none')),
                ADD CONSTRAINT chk_msg_omni_bindings_status
                    CHECK (status IN ('open', 'pending', 'resolved', 'archived')),
                ADD CONSTRAINT chk_msg_omni_bindings_acl_ver
                    CHECK (acl_version >= 1);

            CREATE UNIQUE INDEX uq_msg_omni_bindings_active_thread
                ON comms.msg_omnichannel_bindings (company_id, provider, connector_account_id, external_thread_id)
                WHERE status IN ('open', 'pending');
        SQL);

        // 1.5 comms.msg_omnichannel_delivery_log (L2-33 company-qualified FK + Layer-3 Hard Whisper Barrier)
        $schema->create('comms.msg_omnichannel_delivery_log', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('binding_id');
            $table->uuid('chatom_message_id')->nullable();
            $table->text('direction');
            $table->text('message_kind');
            $table->text('provider');
            $table->text('external_message_id')->nullable();
            $table->text('external_idempotency_key');
            $table->text('delivery_status')->default('queued');
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->unique(['company_id', 'external_idempotency_key'], 'uq_msg_omni_log_idempotency');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE comms.msg_omnichannel_delivery_log
                ADD CONSTRAINT fk_msg_omni_log_binding_scoped
                    FOREIGN KEY (company_id, binding_id)
                    REFERENCES comms.msg_omnichannel_bindings (company_id, id)
                    ON DELETE CASCADE,
                ADD CONSTRAINT chk_msg_omni_log_direction
                    CHECK (direction IN ('inbound', 'outbound')),
                ADD CONSTRAINT chk_msg_omni_log_no_whisper
                    CHECK (message_kind IN ('external_inbound', 'external_reply', 'template_reply'));

            CREATE UNIQUE INDEX uq_msg_omni_log_provider_ext_id
                ON comms.msg_omnichannel_delivery_log (company_id, provider, external_message_id)
                WHERE external_message_id IS NOT NULL;
        SQL);

        // 1.6 L2-31: Host Outbound Webhooks (`comms.webhook_subscriptions`, `webhook_deliveries`, `webhook_dlq`)
        //     Independent of vendor Chatom webhook tables; governed by Proxyma egress + 4-policy ENABLE+FORCE RLS.
        $schema->create('comms.webhook_subscriptions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->text('target_url');
            $table->uuid('active_role_id')->nullable(); // Optional FLS projection scope (logical ref V3)
            $table->binary('signing_secret_encrypted'); // AES-256-GCM+AAD
            $table->binary('previous_secret_encrypted')->nullable();
            $table->timestampTz('previous_secret_expires_at', 6)->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('consecutive_failures')->default(0);
            $table->timestampTz('circuit_open_until', 6)->nullable();
            $table->uuid('created_by');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_webhook_subs_company_id');
            $table->index(['company_id', 'is_active'], 'idx_webhook_subs_company_active');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE comms.webhook_subscriptions
                ADD COLUMN event_types text[] NOT NULL DEFAULT ARRAY[]::text[],
                ADD CONSTRAINT chk_webhook_subs_https_url
                    CHECK (target_url ~ '^https://'),
                ADD CONSTRAINT chk_webhook_subs_event_types_nonempty
                    CHECK (cardinality(event_types) >= 1),
                ADD CONSTRAINT chk_webhook_subs_failures_nonneg
                    CHECK (consecutive_failures >= 0);
        SQL);

        $schema->create('comms.webhook_deliveries', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('subscription_id');
            $table->uuid('outbox_event_id');
            $table->text('event_type');
            $table->text('actor_type')->default('human'); // Closed Outbox actor_type preserved to suppress AI egress loops (R2-N01)
            $table->string('payload_jcs_sha256', 96);
            $table->smallInteger('attempt_count')->default(0);
            $table->text('status')->default('pending');
            $table->timestampTz('next_retry_at', 6)->nullable();
            $table->smallInteger('last_http_status')->nullable();
            $table->text('last_error_code')->nullable();
            $table->timestampTz('dead_lettered_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_webhook_deliveries_company_id');
            $table->unique(['company_id', 'subscription_id', 'outbox_event_id'], 'uq_webhook_deliveries_sub_event');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE comms.webhook_deliveries
                ADD CONSTRAINT fk_webhook_deliveries_sub_scoped
                    FOREIGN KEY (company_id, subscription_id)
                    REFERENCES comms.webhook_subscriptions (company_id, id)
                    ON DELETE CASCADE,
                ADD CONSTRAINT chk_webhook_deliveries_actor_type
                    CHECK (actor_type IN ('human', 'ai_agent', 'system', 'anonymous')),
                ADD CONSTRAINT chk_webhook_deliveries_attempts
                    CHECK (attempt_count BETWEEN 0 AND 10),
                ADD CONSTRAINT chk_webhook_deliveries_status
                    CHECK (status IN ('pending', 'delivering', 'succeeded', 'retrying', 'dead_lettered'));

            CREATE INDEX idx_webhook_deliveries_retry_queue
                ON comms.webhook_deliveries (next_retry_at ASC, id ASC)
                WHERE status IN ('pending', 'retrying');
        SQL);

        $schema->create('comms.webhook_dlq', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('delivery_id');
            $table->uuid('subscription_id');
            $table->uuid('outbox_event_id');
            $table->string('payload_jcs_sha256', 96);
            $table->smallInteger('attempt_count');
            $table->smallInteger('last_http_status')->nullable();
            $table->text('last_error_code');
            $table->timestampTz('dead_lettered_at', 6)->useCurrent();
            $table->timestampTz('replayed_at', 6)->nullable();
            $table->uuid('replayed_by')->nullable();

            $table->unique(['company_id', 'delivery_id'], 'uq_webhook_dlq_delivery');
            $table->index(['company_id', 'dead_lettered_at'], 'idx_webhook_dlq_company_time');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE comms.webhook_dlq
                ADD CONSTRAINT fk_webhook_dlq_delivery_scoped
                    FOREIGN KEY (company_id, delivery_id)
                    REFERENCES comms.webhook_deliveries (company_id, id)
                    ON DELETE CASCADE,
                ADD CONSTRAINT fk_webhook_dlq_sub_scoped
                    FOREIGN KEY (company_id, subscription_id)
                    REFERENCES comms.webhook_subscriptions (company_id, id)
                    ON DELETE CASCADE,
                ADD CONSTRAINT chk_webhook_dlq_attempts
                    CHECK (attempt_count >= 1);
        SQL);

        // =====================================================================
        // 2. Schema `social`: Hybrid Company Feed, `requires_ack` (#6/#7)
        //    & Physically Split Anonymous Polls (`#5`, UUIDv4, k >= 5)
        // =====================================================================

        // 2.1 social.feed_post_meta (Safety #6 CHECK)
        $schema->create('social.feed_post_meta', static function (Blueprint $table): void {
            $table->uuid('post_id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable();
            $table->text('surface_kind');
            $table->uuid('surface_target_id');
            $table->uuid('group_id')->nullable();
            $table->text('kind');
            $table->boolean('requires_ack')->default(false);
            $table->boolean('applicable_to_new_hires')->default(false);
            $table->timestampTz('ack_deadline_at', 6)->nullable();
            $table->timestampTz('ack_valid_until', 6)->nullable();
            $table->timestampTz('pinned_until', 6)->nullable();
            $table->bigInteger('comments_count')->default(0); // Host-owned (NEVER added to sck_posts)
            $table->bigInteger('last_comment_seq')->default(0);
            $table->uuid('author_id');
            $table->timestampTz('published_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->index(['company_id', 'published_at', 'post_id'], 'idx_feed_post_meta_keyset');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE social.feed_post_meta
                ADD COLUMN dept_path ext.ltree NULL,
                ADD COLUMN reminder_schedule_hours smallint[] NOT NULL DEFAULT ARRAY[24, 72, 168]::smallint[],
                ADD CONSTRAINT chk_feed_post_meta_surface
                    CHECK (surface_kind IN ('company.feed', 'dept.feed', 'group.feed')),
                ADD CONSTRAINT chk_feed_post_meta_kind
                    CHECK (kind IN ('post', 'announcement', 'poll')),
                -- Safety #6: `requires_ack` strictly restricted to `announcement`
                ADD CONSTRAINT chk_feed_post_meta_requires_ack_announcement
                    CHECK (NOT requires_ack OR kind = 'announcement'),
                ADD CONSTRAINT chk_feed_post_meta_surface_pairing
                    CHECK (
                        (surface_kind = 'company.feed' AND group_id IS NULL AND dept_path IS NULL)
                        OR (surface_kind = 'dept.feed'  AND dept_path IS NOT NULL AND group_id IS NULL)
                        OR (surface_kind = 'group.feed' AND group_id IS NOT NULL AND dept_path IS NULL)
                    );
        SQL);

        // 2.2 social.feed_stream_entries (Hybrid read model + RLS-safe SECURITY DEFINER GIN search)
        $schema->create('social.feed_stream_entries', static function (Blueprint $table): void {
            $table->uuid('post_id')->primary();
            $table->uuid('company_id')->nullable();
            $table->text('surface_kind');
            $table->uuid('group_id')->nullable();
            $table->text('kind');
            $table->boolean('requires_ack')->default(false);
            $table->timestampTz('pinned_until', 6)->nullable();
            $table->uuid('author_id');
            $table->text('title');
            $table->text('body_plain')->nullable();
            $table->boolean('is_erased')->default(false);
            $table->timestampTz('published_at', 6)->useCurrent();

            $table->foreign('post_id', 'fk_feed_stream_entries_meta')
                ->references('post_id')->on('social.feed_post_meta')->cascadeOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE social.feed_stream_entries
                ADD COLUMN dept_path ext.ltree NULL,
                ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (
                    setweight(to_tsvector('russian', COALESCE(title, '')), 'A')
                    || setweight(to_tsvector('simple', COALESCE(title, '')), 'A')
                    || setweight(to_tsvector('russian', COALESCE(body_plain, '')), 'B')
                ) STORED,
                ADD CONSTRAINT chk_feed_stream_entries_requires_ack
                    CHECK (NOT requires_ack OR kind = 'announcement');

            CREATE INDEX idx_feed_stream_entries_keyset
                ON social.feed_stream_entries (company_id, published_at DESC, post_id DESC)
                WHERE NOT is_erased;
            CREATE INDEX idx_feed_stream_entries_dept_gist
                ON social.feed_stream_entries USING gist (dept_path ext.gist_ltree_ops(siglen=64));
            CREATE INDEX idx_feed_stream_entries_fts_gin
                ON social.feed_stream_entries USING gin (search_vector);
            CREATE INDEX idx_feed_stream_entries_title_trgm
                ON social.feed_stream_entries USING gin (title ext.gin_trgm_ops);

            -- L2-02 / L2-20 / L2-39: Authoritative audience-checked feed search & read helpers
            -- Narrow SELECT grants for `org_tree_reader` before privileged DBA bootstrap
            GRANT SELECT ON social.feed_stream_entries TO org_tree_reader;
            GRANT SELECT ON org.org_departments, org.org_department_members TO org_tree_reader;

            DO $$
            BEGIN
                IF to_regclass('social.sck_group_members') IS NOT NULL THEN
                    GRANT SELECT ON social.sck_group_members TO org_tree_reader;
                END IF;
            END;
            $$;
        SQL);

        $bootstrapDb->unprepared(<<<'SQL'
            -- Privileged DBA bootstrap step (flexcrm_bootstrap_admin): install org_tree_reader-owned
            -- audience & search SECURITY DEFINER helpers (L2-02, L2-20, L2-39).
            -- Uses SocKit's real `gm.actor_ref` & `gm.state = 'active'` and ONE identical company-bound
            -- department-path predicate in BOTH ordinary reads and `social.search_feed_ids_v1()`.
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';

            DO $$
            BEGIN
                IF NOT pg_catalog.pg_has_role(current_user, 'org_tree_reader', 'MEMBER') THEN
                    RAISE EXCEPTION 'L2-02: privileged DBA bootstrap role (flexcrm_bootstrap_admin) with org_tree_reader membership required'
                        USING ERRCODE = '42501';
                END IF;
            END;
            $$;

            GRANT CREATE ON SCHEMA social TO org_tree_reader;
            SET LOCAL ROLE org_tree_reader;

            CREATE OR REPLACE FUNCTION social.can_read_feed_audience_v1(
                p_company_id uuid,
                p_surface_kind text,
                p_dept_path ext.ltree,
                p_group_id uuid
            ) RETURNS boolean
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, social, org, ext, pg_temp
            AS $$
            DECLARE
                v_account_id uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_actor_id   uuid := NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid;
                v_vis_cids   uuid[] := COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
                v_in_group   boolean := false;
            BEGIN
                IF v_account_id IS NULL OR v_actor_id IS NULL OR cardinality(v_vis_cids) = 0 THEN
                    RETURN false;
                END IF;

                IF p_company_id IS NOT NULL AND NOT (p_company_id = ANY(v_vis_cids)) THEN
                    RETURN false;
                END IF;

                IF p_surface_kind = 'company.feed' THEN
                    RETURN true;
                END IF;

                IF p_surface_kind = 'dept.feed' THEN
                    -- L2-20: Strictly company-bound department-path predicate (identical to search_feed_ids_v1)
                    IF p_company_id IS NULL OR p_dept_path IS NULL THEN
                        RETURN false;
                    END IF;
                    RETURN EXISTS (
                        SELECT 1
                          FROM org.org_department_members dm
                          JOIN org.org_departments d
                            ON d.company_id = dm.company_id
                           AND d.id = dm.department_id
                           AND d.deleted_at IS NULL
                         WHERE dm.user_id = v_actor_id
                           AND dm.company_id = p_company_id
                           AND dm.company_id = ANY(v_vis_cids)
                           AND (p_dept_path <@ d.path OR d.path <@ p_dept_path)
                    );
                END IF;

                IF p_surface_kind = 'group.feed' THEN
                    IF p_group_id IS NULL OR to_regclass('social.sck_group_members') IS NULL THEN
                        RETURN false;
                    END IF;
                    -- L2-20: Real SocKit columns `gm.actor_ref` & `gm.state = 'active'` (InitialSchema.php:49-55)
                    EXECUTE $q$
                        SELECT EXISTS (
                            SELECT 1
                              FROM social.sck_group_members gm
                             WHERE gm.group_id = $1
                               AND gm.actor_ref = ('user:' || $2::text)
                               AND gm.state = 'active'
                        )
                    $q$ INTO v_in_group USING p_group_id, v_actor_id;
                    RETURN COALESCE(v_in_group, false);
                END IF;

                RETURN false;
            END;
            $$;

            CREATE OR REPLACE FUNCTION social.search_feed_ids_v1(
                p_query text,
                p_dept_paths ext.ltree[] DEFAULT NULL,
                p_group_ids uuid[] DEFAULT NULL,
                p_limit int DEFAULT 20
            ) RETURNS TABLE(post_id uuid, rank numeric)
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, social, org, ext, pg_temp
            AS $$
            DECLARE
                v_account_id     uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_actor_id       uuid := NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid;
                v_vis_cids       uuid[] := COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
                v_auth_group_ids uuid[] := ARRAY[]::uuid[];
                v_tsq            tsquery;
            BEGIN
                -- L2-20: Fail closed when account_id, actor_id, or visible_company_ids is uninitialized
                IF v_account_id IS NULL OR v_actor_id IS NULL OR cardinality(v_vis_cids) = 0 THEN
                    RETURN;
                END IF;

                IF p_query IS NULL OR btrim(p_query) = '' THEN
                    RETURN;
                END IF;

                v_tsq := pg_catalog.websearch_to_tsquery('russian', p_query);

                -- L2-20: Derive authoritative caller group memberships from real SocKit columns
                -- `gm.actor_ref` & `gm.state = 'active'`, narrowed by optional p_group_ids filter
                IF to_regclass('social.sck_group_members') IS NOT NULL THEN
                    EXECUTE $q$
                        SELECT COALESCE(array_agg(DISTINCT gm.group_id), ARRAY[]::uuid[])
                          FROM social.sck_group_members gm
                         WHERE gm.actor_ref = ('user:' || $1::text)
                           AND gm.state = 'active'
                           AND ($2 IS NULL OR gm.group_id = ANY($2))
                    $q$ INTO v_auth_group_ids USING v_actor_id, p_group_ids;
                END IF;

                RETURN QUERY
                SELECT e.post_id,
                       pg_catalog.ts_rank(e.search_vector, v_tsq, 2)::numeric AS rank
                  FROM social.feed_stream_entries e
                 WHERE NOT e.is_erased
                   AND (e.company_id IS NULL OR e.company_id = ANY(v_vis_cids))
                   AND e.search_vector @@ v_tsq
                   AND (
                       e.surface_kind = 'company.feed'
                       OR (
                           -- L2-20: ONE identical company-bound department-path predicate matching
                           -- social.can_read_feed_audience_v1(); caller-supplied p_dept_paths can ONLY narrow!
                           e.surface_kind = 'dept.feed'
                           AND e.company_id IS NOT NULL
                           AND e.dept_path IS NOT NULL
                           AND (
                               p_dept_paths IS NULL
                               OR e.dept_path <@ ANY(p_dept_paths)
                               OR e.dept_path @> ANY(p_dept_paths)
                           )
                           AND EXISTS (
                               SELECT 1
                                 FROM org.org_department_members dm
                                 JOIN org.org_departments d
                                   ON d.company_id = dm.company_id
                                  AND d.id = dm.department_id
                                  AND d.deleted_at IS NULL
                                WHERE dm.user_id = v_actor_id
                                  AND dm.company_id = e.company_id
                                  AND dm.company_id = ANY(v_vis_cids)
                                  AND (e.dept_path <@ d.path OR d.path <@ e.dept_path)
                           )
                       )
                       OR (
                           e.surface_kind = 'group.feed'
                           AND cardinality(v_auth_group_ids) > 0
                           AND e.group_id = ANY(v_auth_group_ids)
                       )
                   )
                 ORDER BY rank DESC, e.published_at DESC, e.post_id DESC
                 LIMIT LEAST(GREATEST(COALESCE(p_limit, 20), 1), 100);
            END;
            $$;

            REVOKE ALL ON FUNCTION social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid) FROM PUBLIC;
            REVOKE ALL ON FUNCTION social.search_feed_ids_v1(text, ext.ltree[], uuid[], int) FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid)
                TO comms_social_runtime, comms_social_worker;
            GRANT EXECUTE ON FUNCTION social.search_feed_ids_v1(text, ext.ltree[], uuid[], int)
                TO comms_social_runtime, comms_social_worker;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA social FROM org_tree_reader;
        SQL);

        // 2.3 social.feed_announcements_ack (Safety #6 CHECK/guard & Safety #7 idempotent UPSERT)
        $schema->create('social.feed_announcements_ack', static function (Blueprint $table): void {
            $table->uuid('post_id');
            $table->uuid('user_id');
            $table->uuid('company_id')->nullable();
            $table->text('post_kind')->default('announcement');
            $table->timestampTz('acknowledged_at', 6)->useCurrent();

            $table->primary(['post_id', 'user_id'], 'pk_feed_announcements_ack');
            $table->foreign('post_id', 'fk_feed_announcements_ack_post')
                ->references('post_id')->on('social.feed_post_meta')->cascadeOnDelete();
        });

        $db->unprepared(<<<'SQL'
            -- Safety #6: DB-level CHECK + trigger proving acknowledged target is an announcement with requires_ack = true
            ALTER TABLE social.feed_announcements_ack
                ADD CONSTRAINT chk_feed_announcements_ack_kind
                    CHECK (post_kind = 'announcement');

            CREATE OR REPLACE FUNCTION social.trg_feed_announcements_ack_guard()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1
                    FROM social.feed_post_meta m
                    WHERE m.post_id = NEW.post_id
                      AND m.kind = 'announcement'
                      AND m.requires_ack = true
                ) THEN
                    RAISE EXCEPTION 'Safety #6 violation: post % is not an announcement with requires_ack = true', NEW.post_id
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_feed_announcements_ack_enforce_kind
                BEFORE INSERT OR UPDATE ON social.feed_announcements_ack
                FOR EACH ROW
                EXECUTE FUNCTION social.trg_feed_announcements_ack_guard();
        SQL);

        // 2.4 social.feed_announcement_targets (dynamic compliance tracking + WakeupDriver reminders)
        $schema->create('social.feed_announcement_targets', static function (Blueprint $table): void {
            $table->uuid('post_id');
            $table->uuid('user_id');
            $table->uuid('company_id')->nullable();
            $table->text('status')->default('pending');
            $table->timestampTz('enrolled_at', 6)->useCurrent();
            $table->timestampTz('acknowledged_at', 6)->nullable();
            $table->timestampTz('exempted_at', 6)->nullable();
            $table->smallInteger('reminder_count')->default(0);
            $table->timestampTz('last_reminded_at', 6)->nullable();
            $table->timestampTz('next_reminder_at', 6)->nullable();

            $table->primary(['post_id', 'user_id'], 'pk_feed_announcement_targets');
            $table->foreign('post_id', 'fk_feed_announcement_targets_post')
                ->references('post_id')->on('social.feed_post_meta')->cascadeOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE social.feed_announcement_targets
                SET (fillfactor = 80);

            ALTER TABLE social.feed_announcement_targets
                ADD CONSTRAINT chk_feed_announcement_targets_status
                    CHECK (status IN ('pending', 'acknowledged', 'exempt_terminated', 'exempt_transferred'));

            CREATE INDEX idx_feed_announcement_targets_reminders
                ON social.feed_announcement_targets (next_reminder_at ASC, post_id)
                WHERE status = 'pending' AND next_reminder_at IS NOT NULL;
        SQL);

        // 2.5 Physically Split Anonymous Polls (Safety #5: UUIDv4 ballots, 0 user_id, k >= 5)
        $schema->create('social.feed_polls', static function (Blueprint $table): void {
            $table->uuid('poll_id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('post_id')->unique('uq_feed_polls_post');
            $table->uuid('company_id')->nullable();
            $table->text('question');
            $table->boolean('is_anonymous')->default(false);
            $table->boolean('allow_multiple')->default(false);
            $table->boolean('allow_vote_change')->default(false);
            $table->smallInteger('k_anonymity_min')->default(5); // Zero admin override!
            $table->timestampTz('closes_at', 6)->nullable();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->foreign('post_id', 'fk_feed_polls_post')
                ->references('post_id')->on('social.feed_post_meta')->cascadeOnDelete();
        });

        $schema->create('social.feed_poll_options', static function (Blueprint $table): void {
            $table->uuid('option_id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('poll_id');
            $table->uuid('company_id')->nullable();
            $table->smallInteger('position');
            $table->text('label');

            $table->foreign('poll_id', 'fk_feed_poll_options_poll')
                ->references('poll_id')->on('social.feed_polls')->cascadeOnDelete();

            $table->unique(['poll_id', 'position'], 'uq_feed_poll_options_pos');
        });

        // Participation table: STRICTLY ZERO `option_id` column + 1-hour quantized bucket
        $schema->create('social.feed_poll_participation', static function (Blueprint $table): void {
            $table->uuid('poll_id');
            $table->uuid('user_id');
            $table->uuid('company_id')->nullable();
            $table->timestampTz('voted_bucket_at', 6)->default(DB::raw("date_trunc('hour', clock_timestamp())"));

            $table->primary(['poll_id', 'user_id'], 'pk_feed_poll_participation');
            $table->foreign('poll_id', 'fk_feed_poll_participation_poll')
                ->references('poll_id')->on('social.feed_polls')->cascadeOnDelete();
        });

        // Ballots table: STRICTLY ZERO `user_id` column + UUIDv4 PK (`gen_random_uuid()`, NOT `uuidv7()`)
        $schema->create('social.feed_poll_ballots', static function (Blueprint $table): void {
            $table->uuid('ballot_id')->default(DB::raw('gen_random_uuid()'))->primary(); // UUIDv4 anti-timing!
            $table->uuid('poll_id');
            $table->uuid('option_id');
            $table->uuid('company_id')->nullable();
            $table->binary('ballot_token_hash')->nullable(); // HMAC-SHA256 only when allow_vote_change=true; nulled at close
            $table->timestampTz('cast_bucket_at', 6)->default(DB::raw("date_trunc('hour', clock_timestamp())"));

            $table->foreign('poll_id', 'fk_feed_poll_ballots_poll')
                ->references('poll_id')->on('social.feed_polls')->cascadeOnDelete();
            $table->foreign('option_id', 'fk_feed_poll_ballots_option')
                ->references('option_id')->on('social.feed_poll_options')->cascadeOnDelete();

            $table->index(['poll_id', 'option_id'], 'idx_feed_poll_ballots_tally');
        });

        $schema->create('social.feed_poll_ephemeral_keys', static function (Blueprint $table): void {
            $table->uuid('poll_id')->primary();
            $table->uuid('company_id')->nullable();
            $table->binary('ciphertext')->nullable();
            $table->timestampTz('destroyed_at', 6)->nullable();

            $table->foreign('poll_id', 'fk_feed_poll_keys_poll')
                ->references('poll_id')->on('social.feed_polls')->cascadeOnDelete();
        });

        $schema->create('social.feed_poll_public_votes', static function (Blueprint $table): void {
            $table->uuid('poll_id');
            $table->uuid('option_id');
            $table->uuid('user_id');
            $table->uuid('company_id')->nullable();
            $table->timestampTz('voted_at', 6)->useCurrent();

            $table->primary(['poll_id', 'option_id', 'user_id'], 'pk_feed_poll_public_votes');
            $table->foreign('poll_id', 'fk_feed_poll_pub_poll')
                ->references('poll_id')->on('social.feed_polls')->cascadeOnDelete();
            $table->foreign('option_id', 'fk_feed_poll_pub_option')
                ->references('option_id')->on('social.feed_poll_options')->cascadeOnDelete();
        });

        $db->unprepared(<<<'SQL'
            -- L2-34: Hard DB minimum k >= 5 (zero admin override) and option ceiling 1..50 (Enterprise max)
            ALTER TABLE social.feed_polls
                ADD CONSTRAINT chk_feed_polls_k_anonymity CHECK (k_anonymity_min >= 5);

            ALTER TABLE social.feed_poll_options
                ADD CONSTRAINT chk_feed_poll_options_pos CHECK (position BETWEEN 1 AND 50);

            ALTER TABLE social.feed_poll_ephemeral_keys
                ADD CONSTRAINT chk_feed_poll_keys_shredded
                    CHECK ((ciphertext IS NULL) = (destroyed_at IS NOT NULL));

            CREATE UNIQUE INDEX uq_feed_poll_ballots_revocable_token
                ON social.feed_poll_ballots (poll_id, ballot_token_hash, option_id)
                WHERE ballot_token_hash IS NOT NULL;

            -- Safety #5 guard: blocks identified public vote writes on anonymous polls (SQLSTATE 23514)
            CREATE OR REPLACE FUNCTION social.forbid_public_vote_on_anonymous_poll()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM social.feed_polls
                    WHERE poll_id = NEW.poll_id AND is_anonymous = true
                ) THEN
                    RAISE EXCEPTION 'Cannot record identified public vote on anonymous poll %', NEW.poll_id
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_feed_poll_public_votes_guard
                BEFORE INSERT OR UPDATE ON social.feed_poll_public_votes
                FOR EACH ROW
                EXECUTE FUNCTION social.forbid_public_vote_on_anonymous_poll();
        SQL);

        // =====================================================================
        // 3. Schema `audit`: Monthly Partitioned WORM `sys_audit_log` (NO DEFAULT),
        //    BRIN Indexes, RFC 6962 Merkle Roots & Notification Delivery Intents
        // =====================================================================
        $db->unprepared(<<<'SQL'
            CREATE TABLE audit.sys_audit_log (
                id                  uuid           NOT NULL DEFAULT uuidv7(),
                seq                 bigint         GENERATED ALWAYS AS IDENTITY,
                created_at          timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                tx_id               xid8           NOT NULL DEFAULT pg_current_xact_id(),
                company_id          uuid           NULL,
                actor_json          jsonb          NOT NULL,
                action              text           NOT NULL,
                entity_type         text           NOT NULL,
                entity_id           text           NOT NULL,
                before_diff         jsonb          NULL,
                after_diff          jsonb          NULL,
                operation_id        text           NOT NULL,
                traceparent         text           NULL,
                redaction_version   smallint       NOT NULL DEFAULT 1,
                leaf_hash           bytea          NOT NULL,
                pii_diff_ciphertext bytea          NULL,
                pii_subject_key_id  uuid           NULL,
                PRIMARY KEY (created_at, seq),
                CONSTRAINT chk_sys_audit_log_leaf_hash_len CHECK (octet_length(leaf_hash) = 32)
            ) PARTITION BY RANGE (created_at);

            CREATE UNIQUE INDEX uq_sys_audit_log_id
                ON audit.sys_audit_log (created_at, id);

            -- BRIN indexes (~6 MB vs ~1.9 GB B-tree at 50M rows) + B-tree for zero-gap pg_snapshot_xmin() SIEM poll
            CREATE INDEX idx_sys_audit_log_created_seq_brin
                ON audit.sys_audit_log USING brin (created_at, seq)
                WITH (pages_per_range = 32, autosummarize = on);

            CREATE INDEX idx_sys_audit_log_tx_id_brin
                ON audit.sys_audit_log USING brin (tx_id)
                WITH (pages_per_range = 32, autosummarize = on);

            CREATE INDEX idx_sys_audit_log_tx_seq_btree
                ON audit.sys_audit_log (tx_id ASC, seq ASC);

            CREATE INDEX idx_sys_audit_log_company_time
                ON audit.sys_audit_log (company_id, created_at DESC, seq DESC);

            -- WORM immutability triggers (SQLSTATE 42501 on UPDATE / DELETE / TRUNCATE)
            CREATE OR REPLACE FUNCTION audit.trg_sys_audit_log_worm()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                RAISE EXCEPTION 'audit.sys_audit_log is strictly append-only (WORM)'
                    USING ERRCODE = '42501';
            END;
            $$;

            CREATE TRIGGER trg_sys_audit_log_no_ud
                BEFORE UPDATE OR DELETE ON audit.sys_audit_log
                FOR EACH ROW
                EXECUTE FUNCTION audit.trg_sys_audit_log_worm();

            CREATE TRIGGER trg_sys_audit_log_no_trunc
                BEFORE TRUNCATE ON audit.sys_audit_log
                FOR EACH STATEMENT
                EXECUTE FUNCTION audit.trg_sys_audit_log_worm();

            -- Partition factory (NO DEFAULT partition; enables ENABLE+FORCE RLS on every child partition)
            CREATE OR REPLACE FUNCTION audit.ensure_audit_partition(p_month date)
            RETURNS void
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_start timestamptz := date_trunc('month', p_month)::timestamptz;
                v_end   timestamptz := (date_trunc('month', p_month) + interval '1 month')::timestamptz;
                v_part  text        := 'sys_audit_log_' || to_char(v_start, '"y"YYYY"m"MM');
            BEGIN
                EXECUTE format(
                    'CREATE TABLE IF NOT EXISTS audit.%I PARTITION OF audit.sys_audit_log FOR VALUES FROM (%L) TO (%L)',
                    v_part, v_start, v_end
                );
                EXECUTE format('ALTER TABLE audit.%I ENABLE ROW LEVEL SECURITY', v_part);
                EXECUTE format('ALTER TABLE audit.%I FORCE  ROW LEVEL SECURITY', v_part);
                EXECUTE format('REVOKE ALL ON TABLE audit.%I FROM PUBLIC', v_part);
                EXECUTE format('GRANT SELECT, INSERT ON TABLE audit.%I TO comms_social_runtime, comms_social_worker', v_part);
                EXECUTE format('REVOKE UPDATE, DELETE, TRUNCATE ON TABLE audit.%I FROM comms_social_runtime, comms_social_worker, PUBLIC', v_part);
                EXECUTE format('GRANT SELECT ON TABLE audit.%I TO flexcrm_archiver, flexcrm_replicator', v_part);
            END;
            $$;

            SELECT audit.ensure_audit_partition((date_trunc('month', current_date) + (n || ' month')::interval)::date)
              FROM generate_series(0, 3) AS n;
        SQL);

        // 3.2 audit.audit_merkle_roots (RFC 6962 + Ed25519 seals)
        $db->unprepared(<<<'SQL'
            CREATE TABLE audit.audit_merkle_roots (
                seal_seq            bigint         GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                partition_name      text           NOT NULL,
                tx_id_min           xid8           NOT NULL,
                tx_id_max           xid8           NOT NULL,
                seq_min             bigint         NOT NULL,
                seq_max             bigint         NOT NULL,
                leaf_count          integer        NOT NULL CHECK (leaf_count > 0),
                merkle_root         bytea          NOT NULL CHECK (octet_length(merkle_root) = 32),
                prev_chain_hash     bytea          NOT NULL CHECK (octet_length(prev_chain_hash) = 32),
                chain_hash          bytea          NOT NULL CHECK (octet_length(chain_hash) = 32),
                signing_key_id      text           NOT NULL,
                ed25519_signature   bytea          NOT NULL CHECK (octet_length(ed25519_signature) = 64),
                external_anchor_ref text           NULL,
                sealed_at           timestamptz(6) NOT NULL DEFAULT clock_timestamp()
            );
        SQL);

        // 3.3 audit.ntf_realtime_delivery_intents (UNIQUE(source_event_id, recipient_id))
        $schema->create('audit.ntf_realtime_delivery_intents', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('source_event_id');
            $table->uuid('recipient_id');
            $table->uuid('company_id')->nullable();
            $table->text('delivery_mode');
            $table->text('channel_name');
            $table->text('event_name');
            $table->jsonb('payload_json')->default(DB::raw("'{}'::jsonb"));
            $table->boolean('is_mandatory_immediate')->default(false);
            $table->text('state')->default('pending');
            $table->smallInteger('attempts')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at', 6)->nullable();
            $table->timestampTz('available_at', 6)->useCurrent();
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->unique(['source_event_id', 'recipient_id'], 'uq_ntf_rt_intents_event_recipient');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE audit.ntf_realtime_delivery_intents
                SET (fillfactor = 75, autovacuum_parallel_workers = 2);

            ALTER TABLE audit.ntf_realtime_delivery_intents
                ADD CONSTRAINT chk_ntf_rt_intents_mode
                    CHECK (delivery_mode IN ('user_private', 'channel_broadcast')),
                ADD CONSTRAINT chk_ntf_rt_intents_payload_size
                    CHECK (octet_length(payload_json::text) <= 8192),
                ADD CONSTRAINT chk_ntf_rt_intents_state
                    CHECK (state IN ('pending', 'submitting', 'completed', 'uncertain', 'expired_stale', 'dead_letter'));
        SQL);

        // =====================================================================
        // 4. ENABLE + FORCE RLS Policies Across `comms`, `social` (`feed_*`), `audit`
        //    (L2-01 Outer ::uuid[] Cast; L2-06 4-Policy Template A; L2-19 Command-Specific
        //    Nullable-Company Holding Guard + Dedicated Worker Producer Policies; L2-20 Audience)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            -- 4.1 Command-Specific 4-Policy Template A on company_id NOT NULL tables in `comms`
            --     (incl. L2-33 msg_omnichannel_bindings & L2-31 host webhook_* tables;
            --     msg_omnichannel_delivery_log has stricter producer/worker policies in 4.1b per L2-19!)
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'msg_entity_channels',
                    'msg_entity_subscriptions',
                    'msg_omnichannel_bindings',
                    'webhook_subscriptions',
                    'webhook_deliveries',
                    'webhook_dlq'
                ] LOOP
                    EXECUTE format('ALTER TABLE comms.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE comms.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON comms.%I
                            AS PERMISSIVE FOR SELECT TO comms_social_runtime, comms_social_worker
                            USING (
                                company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON comms.%I
                            AS PERMISSIVE FOR INSERT TO comms_social_runtime, comms_social_worker
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON comms.%I
                            AS PERMISSIVE FOR UPDATE TO comms_social_runtime, comms_social_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_update', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON comms.%I
                            AS PERMISSIVE FOR DELETE TO comms_social_runtime, comms_social_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON comms.%I
                            AS PERMISSIVE FOR ALL TO comms_social_maintenance, comms_social_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 4.1b L2-19: `comms.msg_omnichannel_delivery_log` — scoped SELECT/INSERT for producer;
            --      worker-only lifecycle UPDATE; ZERO HTTP runtime UPDATE or DELETE policies!
            ALTER TABLE comms.msg_omnichannel_delivery_log ENABLE ROW LEVEL SECURITY;
            ALTER TABLE comms.msg_omnichannel_delivery_log FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_msg_omnichannel_delivery_log_select ON comms.msg_omnichannel_delivery_log
                AS PERMISSIVE FOR SELECT TO comms_social_runtime, comms_social_worker
                USING (
                    company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_msg_omnichannel_delivery_log_insert ON comms.msg_omnichannel_delivery_log
                AS PERMISSIVE FOR INSERT TO comms_social_runtime, comms_social_worker
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_msg_omnichannel_delivery_log_worker_update ON comms.msg_omnichannel_delivery_log
                AS PERMISSIVE FOR UPDATE TO comms_social_worker
                USING (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                )
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_msg_omnichannel_delivery_log_system ON comms.msg_omnichannel_delivery_log
                AS PERMISSIVE FOR ALL TO comms_social_maintenance, comms_social_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 4.2 L2-19 & L2-20: Audience-enforced nullable-company feed tables
            --     (`social.feed_post_meta`, `social.feed_stream_entries`)
            --     SELECT enforces ONE identical company-bound dept/group membership predicate as `search_feed_ids_v1()`;
            --     INSERT/UPDATE/DELETE require active company OR `company_mode = 'holding_all'` for NULL rows.
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'feed_post_meta',
                    'feed_stream_entries'
                ] LOOP
                    EXECUTE format('ALTER TABLE social.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE social.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR SELECT TO comms_social_runtime, comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    company_id IS NULL
                                    OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                                )
                                AND (
                                    surface_kind = 'company.feed'
                                    OR social.can_read_feed_audience_v1(company_id, surface_kind, dept_path, group_id)
                                )
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR INSERT TO comms_social_runtime, comms_social_worker
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR UPDATE TO comms_social_runtime, comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_update', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR DELETE TO comms_social_runtime, comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR ALL TO comms_social_maintenance, comms_social_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 4.3 L2-19: Remaining nullable-company `social.feed_*` tables
            --     Command-specific SELECT/INSERT/UPDATE/DELETE requiring `company_mode = 'holding_all'`
            --     for any write/update/delete targeting `company_id IS NULL`.
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'feed_announcements_ack',
                    'feed_announcement_targets',
                    'feed_polls',
                    'feed_poll_options',
                    'feed_poll_participation',
                    'feed_poll_ballots',
                    'feed_poll_ephemeral_keys',
                    'feed_poll_public_votes'
                ] LOOP
                    EXECUTE format('ALTER TABLE social.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE social.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR SELECT TO comms_social_runtime, comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    company_id IS NULL
                                    OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                                )
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR INSERT TO comms_social_runtime, comms_social_worker
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR UPDATE TO comms_social_runtime, comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_update', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR DELETE TO comms_social_runtime, comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON social.%I
                            AS PERMISSIVE FOR ALL TO comms_social_maintenance, comms_social_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 4.4 L2-19: Delivery intent tables (`comms.msg_realtime_publish_intents`,
            --     `audit.ntf_realtime_delivery_intents`) — HTTP runtime gets scoped SELECT & INSERT ONLY
            --     (ZERO runtime UPDATE or DELETE policies/grants!); worker owns lifecycle UPDATEs & cleanup.
            DO $$
            DECLARE
                v_pair text[];
                v_sch  text;
                v_tbl  text;
            BEGIN
                FOREACH v_pair SLICE 1 IN ARRAY ARRAY[
                    ARRAY['comms', 'msg_realtime_publish_intents'],
                    ARRAY['audit', 'ntf_realtime_delivery_intents']
                ] LOOP
                    v_sch := v_pair[1];
                    v_tbl := v_pair[2];

                    EXECUTE format('ALTER TABLE %I.%I ENABLE ROW LEVEL SECURITY', v_sch, v_tbl);
                    EXECUTE format('ALTER TABLE %I.%I FORCE  ROW LEVEL SECURITY', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR SELECT TO comms_social_runtime, comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    company_id IS NULL
                                    OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                                )
                            )
                    $p$, 'p_' || v_tbl || '_select', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR INSERT TO comms_social_runtime
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_runtime_insert', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR INSERT TO comms_social_worker
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    company_id IS NULL
                                    OR (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                )
                            )
                    $p$, 'p_' || v_tbl || '_worker_producer_insert', v_sch, v_tbl);

                    -- L2-19: Lifecycle UPDATE strictly for comms_social_worker ONLY (ZERO comms_social_runtime UPDATE!)
                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR UPDATE TO comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    company_id IS NULL
                                    OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                                )
                            )
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    company_id IS NULL
                                    OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                                )
                            )
                    $p$, 'p_' || v_tbl || '_worker_lease_update', v_sch, v_tbl);

                    -- L2-19: Cleanup DELETE strictly for comms_social_worker ONLY (ZERO comms_social_runtime DELETE!)
                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR DELETE TO comms_social_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    company_id IS NULL
                                    OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                                )
                            )
                    $p$, 'p_' || v_tbl || '_worker_delete', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR ALL TO comms_social_maintenance, comms_social_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_sch, v_tbl);
                END LOOP;
            END;
            $$;

            -- 4.5 audit.sys_audit_log (WORM append-only: command-specific SELECT & INSERT only; 0 UPDATE/DELETE)
            ALTER TABLE audit.sys_audit_log ENABLE ROW LEVEL SECURITY;
            ALTER TABLE audit.sys_audit_log FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_sys_audit_log_select ON audit.sys_audit_log
                AS PERMISSIVE FOR SELECT TO comms_social_runtime, comms_social_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        company_id IS NULL
                        OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    )
                );

            CREATE POLICY p_sys_audit_log_runtime_insert ON audit.sys_audit_log
                AS PERMISSIVE FOR INSERT TO comms_social_runtime
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                         AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                        OR (company_id IS NULL
                            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                    )
                );

            CREATE POLICY p_sys_audit_log_worker_insert ON audit.sys_audit_log
                AS PERMISSIVE FOR INSERT TO comms_social_worker
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        company_id IS NULL
                        OR (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                    )
                );

            CREATE POLICY p_sys_audit_log_system ON audit.sys_audit_log
                AS PERMISSIVE FOR ALL TO comms_social_maintenance, comms_social_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 4.6 audit.audit_merkle_roots (account-wide ENABLE+FORCE RLS)
            ALTER TABLE audit.audit_merkle_roots ENABLE ROW LEVEL SECURITY;
            ALTER TABLE audit.audit_merkle_roots FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_audit_merkle_roots_select ON audit.audit_merkle_roots
                AS PERMISSIVE FOR SELECT TO comms_social_runtime, comms_social_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL);

            CREATE POLICY p_audit_merkle_roots_worker_insert ON audit.audit_merkle_roots
                AS PERMISSIVE FOR INSERT TO comms_social_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL);

            CREATE POLICY p_audit_merkle_roots_system ON audit.audit_merkle_roots
                AS PERMISSIVE FOR ALL TO comms_social_maintenance, comms_social_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- Least-privilege grants (L2-19 HTTP runtime UPDATE/DELETE revoked on intents & delivery log;
            -- WORM REVOKE on sys_audit_log; ZERO TRUNCATE; L2-37 archiver/replicator for owner AND migrator)
            REVOKE ALL ON ALL TABLES IN SCHEMA comms, social, audit FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA comms, social, audit
                TO comms_social_runtime, comms_social_worker;
            -- L2-19: Remove HTTP (comms_social_runtime) UPDATE & DELETE grants on realtime intents & delivery log
            REVOKE UPDATE, DELETE ON comms.msg_realtime_publish_intents
                FROM comms_social_runtime;
            REVOKE UPDATE, DELETE ON comms.msg_omnichannel_delivery_log
                FROM comms_social_runtime;
            REVOKE DELETE ON comms.msg_omnichannel_delivery_log
                FROM comms_social_worker;
            REVOKE UPDATE, DELETE ON audit.ntf_realtime_delivery_intents
                FROM comms_social_runtime;
            REVOKE UPDATE, DELETE, TRUNCATE ON audit.sys_audit_log
                FROM comms_social_runtime, comms_social_worker, PUBLIC;
            REVOKE UPDATE, DELETE, TRUNCATE ON audit.audit_merkle_roots
                FROM comms_social_runtime, comms_social_worker, PUBLIC;
            REVOKE TRUNCATE ON ALL TABLES IN SCHEMA comms, social, audit
                FROM comms_social_runtime, comms_social_worker;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA comms, social, audit
                TO comms_social_runtime, comms_social_worker;

            -- L2-37: Archiver & logical replicator read grants + future partitions (owner AND migrator)
            GRANT SELECT ON ALL TABLES IN SCHEMA comms, social, audit
                TO flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA comms, social, audit
                TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE comms_social_owner IN SCHEMA comms, social, audit
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE comms_social_owner IN SCHEMA comms, social, audit
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE comms_social_migrator IN SCHEMA comms, social, audit
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE comms_social_migrator IN SCHEMA comms, social, audit
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
        SQL);
    }

    public function down(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $this->assertDisposableDownAllowed($conn);

        $db = DB::connection($conn);
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS audit.ntf_realtime_delivery_intents;
            DROP TABLE IF EXISTS audit.audit_merkle_roots;
            DROP FUNCTION IF EXISTS audit.ensure_audit_partition(date);
            DROP TABLE IF EXISTS audit.sys_audit_log CASCADE;
            DROP FUNCTION IF EXISTS audit.trg_sys_audit_log_worm();

            DROP TABLE IF EXISTS social.feed_poll_public_votes;
            DROP FUNCTION IF EXISTS social.forbid_public_vote_on_anonymous_poll();
            DROP TABLE IF EXISTS social.feed_poll_ephemeral_keys;
            DROP TABLE IF EXISTS social.feed_poll_ballots;
            DROP TABLE IF EXISTS social.feed_poll_participation;
            DROP TABLE IF EXISTS social.feed_poll_options;
            DROP TABLE IF EXISTS social.feed_polls;
            DROP TABLE IF EXISTS social.feed_announcement_targets;
            DROP TABLE IF EXISTS social.feed_announcements_ack;
            DROP FUNCTION IF EXISTS social.trg_feed_announcements_ack_guard();
            DROP FUNCTION IF EXISTS social.search_feed_ids_v1(text, ext.ltree[], uuid[], int);
            DROP TABLE IF EXISTS social.feed_stream_entries;
            DROP TABLE IF EXISTS social.feed_post_meta;
            DROP FUNCTION IF EXISTS social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid);

            DROP TABLE IF EXISTS comms.webhook_dlq;
            DROP TABLE IF EXISTS comms.webhook_deliveries;
            DROP TABLE IF EXISTS comms.webhook_subscriptions;
            DROP TABLE IF EXISTS comms.msg_omnichannel_delivery_log;
            DROP TABLE IF EXISTS comms.msg_omnichannel_bindings;
            DROP TABLE IF EXISTS comms.msg_realtime_publish_intents;
            DROP FUNCTION IF EXISTS comms.trg_msg_rt_intents_fsm();
            DROP TABLE IF EXISTS comms.msg_entity_subscriptions;
            DROP TABLE IF EXISTS comms.msg_entity_channels;
        SQL);
    }

    private function assertDisposableDownAllowed(string $connection): void
    {
        $env = (string) config('app.env');
        $host = (string) config("database.connections.{$connection}.host");
        $database = (string) config("database.connections.{$connection}.database");
        $allowHosts = (array) config('flexcrm.guards.destructive_host_allowlist', ['127.0.0.1', 'localhost', 'postgres']);
        $confirmToken = (string) config('flexcrm.guards.confirm_destructive_db', '');

        $okEnv = in_array($env, ['local', 'testing', 'staging'], true);
        $okHost = in_array($host, $allowHosts, true);
        $okDisposableDb = str_starts_with($database, 'flexcrm_test_')
            || str_starts_with($database, 'template_flexcrm_build_')
            || str_starts_with($database, 'flexcrm_sim_');
        $okConfirm = $confirmToken !== '' && hash_equals($database, $confirmToken);

        if (! ($okEnv && $okHost && $okDisposableDb && $okConfirm)) {
            throw new \RuntimeException(
                "4-factor TestResourceGuard refused down() on [{$env}@{$host}/{$database}]."
            );
        }
    }
};
