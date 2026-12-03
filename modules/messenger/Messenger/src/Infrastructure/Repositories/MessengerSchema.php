<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MessengerSchema
{
    public function create(): void
    {
        $this->createChannelScopes();
        $this->createReadState();
        $this->createOmnichannelTables();
        $this->createSearchAndRetention();
        AttachmentIntentSchema::create();
        (new MessengerRls)->install();
    }

    public function drop(): void
    {
        foreach (array_reverse(MessengerRls::TABLES) as $table) {
            Schema::drop('messenger.'.$table);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS messenger.guard_holding_channel_scope_update()');
    }

    private function createChannelScopes(): void
    {
        Schema::create('messenger.msg_channel_scopes', static function (Blueprint $table): void {
            $table->uuid('chatom_channel_id')->primary();
            $table->text('space_key')->default('messenger');
            $table->uuid('company_id')->nullable()->index();
            $table->text('visibility_scope');
            $table->text('channel_kind');
            $table->boolean('is_cross_company')->default(false);
            $table->boolean('is_frozen')->default(false);
            $table->bigInteger('acl_version')->default(1);
            $table->bigInteger('last_message_seq')->default(0);
            $table->bigInteger('last_root_message_seq')->default(0);
            $table->timestampTz('last_message_at', 6)->nullable();
            $table->uuid('created_by');
            $table->foreign('chatom_channel_id')->references('id')->on('messenger.chatom_msg_channels')->cascadeOnDelete();
        });

        Schema::create('messenger.msg_channel_company_grants', static function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
            $table->uuid('chatom_channel_id');
            $table->uuid('company_id');
            $table->boolean('can_invite')->default(false);
            $table->uuid('granted_by');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->foreign('chatom_channel_id')->references('chatom_channel_id')->on('messenger.msg_channel_scopes')->cascadeOnDelete();
            $table->unique(['chatom_channel_id', 'company_id']);
            $table->index(['company_id', 'chatom_channel_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE messenger.msg_channel_scopes
                ADD CHECK (space_key = 'messenger'),
                ADD CHECK (visibility_scope IN ('company_dm','company_public','company_private','holding_dm','holding_shared')),
                ADD CHECK (channel_kind IN ('direct','company_direct','group_dm','team_public','team_private','announcement')),
                ADD CHECK ((company_id IS NOT NULL AND visibility_scope IN ('company_dm','company_public','company_private') AND NOT is_cross_company)
                    OR (company_id IS NULL AND visibility_scope IN ('holding_dm','holding_shared') AND is_cross_company)),
                ADD CHECK (acl_version >= 1 AND last_root_message_seq BETWEEN 0 AND last_message_seq)
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION messenger.guard_holding_channel_scope_update() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $guard$
            BEGIN
                IF current_user IN ('messenger_runtime', 'messenger_worker')
                    AND pg_catalog.current_setting('flexcrm.company_mode', true) IN ('scoped', 'holding_subtree')
                    AND (OLD.company_id IS NULL OR NEW.company_id IS NULL)
                    AND ROW(OLD.chatom_channel_id, OLD.company_id, OLD.visibility_scope, OLD.channel_kind,
                            OLD.is_cross_company, OLD.is_frozen, OLD.acl_version, OLD.created_by)
                        IS DISTINCT FROM
                        ROW(NEW.chatom_channel_id, NEW.company_id, NEW.visibility_scope, NEW.channel_kind,
                            NEW.is_cross_company, NEW.is_frozen, NEW.acl_version, NEW.created_by)
                THEN
                    RAISE EXCEPTION 'Holding channel scope and ACL changes require holding administration' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END;
            $guard$;
            CREATE TRIGGER msg_holding_channel_scope_guard
                BEFORE UPDATE OF chatom_channel_id, company_id, visibility_scope, channel_kind,
                    is_cross_company, is_frozen, acl_version, created_by ON messenger.msg_channel_scopes
                FOR EACH ROW EXECUTE FUNCTION messenger.guard_holding_channel_scope_update()
            SQL);
    }

    private function createReadState(): void
    {
        Schema::create('messenger.msg_member_watermarks', static function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
            $table->uuid('company_id')->nullable();
            $table->uuid('chatom_channel_id');
            $table->uuid('user_id');
            $table->uuid('last_read_message_id')->nullable();
            $table->bigInteger('last_read_seq')->default(0);
            $table->bigInteger('last_read_root_seq')->default(0);
            $table->timestampTz('last_read_at', 6)->nullable();
            $table->integer('unread_mentions_count')->default(0);
            $table->text('notification_level')->default('all');
            $table->unique(['chatom_channel_id', 'user_id']);
            $table->foreign('chatom_channel_id')->references('chatom_channel_id')->on('messenger.msg_channel_scopes')->cascadeOnDelete();
        });

        Schema::create('messenger.msg_thread_subscriptions', static function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
            $table->uuid('company_id')->nullable();
            $table->text('space_key');
            $table->uuid('chatom_channel_id');
            $table->uuid('thread_root_id');
            $table->uuid('user_id');
            $table->bigInteger('last_read_reply_seq')->default(0);
            $table->integer('unread_mentions_count')->default(0);
            $table->boolean('is_muted')->default(false);
            $table->unique(['chatom_channel_id', 'thread_root_id', 'user_id'], 'msg_thread_subscriptions_channel_thread_user_unique');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE messenger.msg_member_watermarks
                ADD CHECK (notification_level IN ('all','mentions_only','muted')),
                ADD CHECK (last_read_root_seq BETWEEN 0 AND last_read_seq AND unread_mentions_count >= 0);
            CREATE INDEX msg_member_watermarks_user_company_idx ON messenger.msg_member_watermarks (user_id, company_id)
                INCLUDE (chatom_channel_id, last_read_seq, last_read_root_seq, unread_mentions_count, notification_level);
            ALTER TABLE messenger.msg_thread_subscriptions
                ADD CHECK (space_key IN ('messenger','entity_discussions','omnichannel')),
                ADD CHECK (last_read_reply_seq >= 0 AND unread_mentions_count >= 0);
            CREATE INDEX msg_thread_subscriptions_user_company_idx ON messenger.msg_thread_subscriptions (user_id, company_id)
                WHERE NOT is_muted
            SQL);
    }

    private function createOmnichannelTables(): void
    {
        Schema::create('messenger.msg_omnichannel_bindings', static function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
            $table->uuid('company_id');
            $table->text('space_key')->default('omnichannel');
            $table->uuid('chatom_channel_id')->unique();
            $table->uuid('crm_conversation_id')->nullable()->unique();
            $table->text('provider');
            $table->uuid('connector_account_id');
            $table->text('external_thread_id');
            $table->text('external_sender_handle');
            $table->text('match_confidence')->default('none');
            $table->text('session_policy');
            $table->timestampTz('customer_service_window_expires_at', 6)->nullable();
            $table->bigInteger('acl_version')->default(1);
            $table->text('status')->default('open');
            $table->unique(['company_id', 'id']);
            $table->foreign('chatom_channel_id')->references('id')->on('messenger.chatom_omni_channels')->restrictOnDelete();
        });

        Schema::create('messenger.msg_omnichannel_delivery_log', static function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('binding_id');
            $table->uuid('chatom_message_id')->nullable();
            $table->text('direction');
            $table->text('message_kind');
            $table->text('provider');
            $table->text('external_message_id')->nullable();
            $table->text('external_idempotency_key');
            $table->text('media_group_id')->nullable();
            $table->text('delivery_status')->default('queued');
            $table->text('provider_error_code')->nullable();
            $table->text('provider_error_detail')->nullable();
            $table->smallInteger('attempts')->default(0);
            foreach (['next_retry_at', 'sent_at', 'delivered_at', 'read_at'] as $timestamp) {
                $table->timestampTz($timestamp, 6)->nullable();
            }
            $table->unique(['company_id', 'external_idempotency_key'], 'msg_omni_delivery_company_idempotency_unique');
            $table->index(['company_id', 'binding_id'], 'msg_omni_delivery_company_binding_idx');
            $table->foreign(['company_id', 'binding_id'], 'msg_omni_delivery_binding_fk')
                ->references(['company_id', 'id'])->on('messenger.msg_omnichannel_bindings')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE messenger.msg_omnichannel_bindings
                ADD CHECK (space_key = 'omnichannel' AND acl_version >= 1),
                ADD CHECK (provider IN ('telegram','whatsapp','email','telephony','webchat')),
                ADD CHECK (match_confidence IN ('exact','fuzzy','none')),
                ADD CHECK (status IN ('open','pending','resolved','archived'));
            CREATE UNIQUE INDEX msg_omni_active_thread_unique ON messenger.msg_omnichannel_bindings
                (company_id, provider, connector_account_id, external_thread_id) WHERE status IN ('open','pending');
            ALTER TABLE messenger.msg_omnichannel_delivery_log
                ADD CHECK (direction IN ('inbound','outbound')),
                ADD CHECK (message_kind IN ('external_inbound','external_reply','template_reply')),
                ADD CHECK (attempts >= 0);
            CREATE UNIQUE INDEX msg_omni_delivery_external_message_unique ON messenger.msg_omnichannel_delivery_log
                (company_id, provider, external_message_id) WHERE external_message_id IS NOT NULL
            SQL);
    }

    private function createSearchAndRetention(): void
    {
        Schema::create('messenger.msg_search_index', static function (Blueprint $table): void {
            $table->uuid('message_id')->primary();
            $table->uuid('company_id')->nullable();
            $table->text('space_key');
            $table->uuid('chatom_channel_id')->index();
            $table->text('entity_type')->nullable();
            $table->uuid('entity_id')->nullable();
            $table->uuid('sender_id');
            $table->text('visibility_scope');
            $table->text('message_visibility');
            $table->text('body_normalized');
            $table->timestampTz('message_created_at', 6);
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->index(['company_id', 'space_key', 'message_created_at']);
        });

        Schema::create('messenger.msg_retention_policies', static function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
            $table->uuid('company_id');
            $table->text('space_key');
            $table->uuid('chatom_channel_id')->nullable();
            $table->integer('retain_days');
            $table->boolean('preserve_pinned')->default(true);
            $table->boolean('files_only')->default(false);
            $table->boolean('is_enabled')->default(true);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE messenger.msg_search_index
                ADD CHECK (message_visibility IN ('internal_team','external_visible','internal_whisper')),
                ADD CHECK (space_key IN ('messenger','entity_discussions','omnichannel')),
                ADD COLUMN tsv_ru_en tsvector GENERATED ALWAYS AS
                    (pg_catalog.to_tsvector('pg_catalog.russian'::regconfig, body_normalized) ||
                     pg_catalog.to_tsvector('pg_catalog.english'::regconfig, body_normalized)) STORED;
            CREATE INDEX msg_search_tsv_ru_en_idx ON messenger.msg_search_index USING gin (tsv_ru_en);
            CREATE INDEX msg_search_body_trgm_idx ON messenger.msg_search_index USING gin (body_normalized ext.gin_trgm_ops);
            ALTER TABLE messenger.msg_retention_policies
                ADD CHECK (retain_days >= 1),
                ADD CHECK (space_key IN ('messenger','entity_discussions','omnichannel'));
            CREATE UNIQUE INDEX msg_retention_company_space_unique ON messenger.msg_retention_policies
                (company_id, space_key) WHERE chatom_channel_id IS NULL;
            CREATE UNIQUE INDEX msg_retention_company_channel_unique ON messenger.msg_retention_policies
                (company_id, chatom_channel_id) WHERE chatom_channel_id IS NOT NULL
            SQL);
    }
}
