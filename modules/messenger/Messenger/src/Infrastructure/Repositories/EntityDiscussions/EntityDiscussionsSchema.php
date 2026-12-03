<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use Illuminate\Support\Facades\DB;

final class EntityDiscussionsSchema
{
    public function install(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE messenger.msg_entity_channels (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                space_key text NOT NULL DEFAULT 'entity_discussions' CHECK (space_key = 'entity_discussions'),
                entity_type text NOT NULL CHECK (entity_type IN (
                    'task','deal','request','lead','company','contact','document','post','ticket','vertical_record'
                )),
                entity_id uuid NOT NULL,
                chatom_channel_id uuid NOT NULL UNIQUE REFERENCES messenger.chatom_ent_channels(id) ON DELETE RESTRICT,
                acl_version bigint NOT NULL DEFAULT 1 CHECK (acl_version >= 1),
                status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived','erased')),
                channel_mode text NOT NULL DEFAULT 'normal',
                merged_into_entity_type text NULL,
                merged_into_entity_id uuid NULL,
                last_message_seq bigint NOT NULL DEFAULT 0 CHECK (last_message_seq >= 0),
                active_msg_count bigint NOT NULL DEFAULT 0 CHECK (active_msg_count >= 0),
                last_message_at timestamptz(6),
                UNIQUE (company_id, space_key, entity_type, entity_id),
                UNIQUE (company_id, chatom_channel_id),
                CONSTRAINT chk_entity_channels_channel_mode CHECK (
                    (channel_mode = 'normal' AND merged_into_entity_type IS NULL AND merged_into_entity_id IS NULL)
                    OR (channel_mode = 'read_only_merged' AND merged_into_entity_type IS NOT NULL AND merged_into_entity_id IS NOT NULL)
                )
            );
            CREATE INDEX idx_msg_entity_channels_lookup ON messenger.msg_entity_channels (company_id, entity_type, entity_id)
                INCLUDE (chatom_channel_id, acl_version, status, last_message_seq);
            CREATE TABLE messenger.msg_entity_subscriptions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                chatom_channel_id uuid NOT NULL,
                user_id uuid NOT NULL,
                subscription_reason text NOT NULL CHECK (subscription_reason IN (
                    'creator','owner','assignee','watcher','participant','mention','manual'
                )),
                is_following boolean NOT NULL DEFAULT true,
                binding_state text NOT NULL DEFAULT 'active',
                last_acl_version bigint NOT NULL DEFAULT 0,
                notification_level text NOT NULL DEFAULT 'all' CHECK (notification_level IN ('all','mentions_only','muted')),
                last_read_message_id uuid,
                last_read_seq bigint NOT NULL DEFAULT 0 CHECK (last_read_seq >= 0),
                unread_mentions_count integer NOT NULL DEFAULT 0 CHECK (unread_mentions_count >= 0),
                FOREIGN KEY (company_id, chatom_channel_id)
                    REFERENCES messenger.msg_entity_channels(company_id, chatom_channel_id) ON DELETE CASCADE,
                UNIQUE (company_id, chatom_channel_id, user_id),
                CONSTRAINT chk_entity_subscriptions_binding_state CHECK (
                    binding_state IN ('active','suspended_by_role','suspended_by_seat','revoked')
                ),
                CONSTRAINT chk_entity_subscriptions_last_acl_version CHECK (last_acl_version >= 0)
            );
            CREATE INDEX idx_msg_entity_subs_unread_badge ON messenger.msg_entity_subscriptions (company_id, user_id)
                INCLUDE (chatom_channel_id, last_read_seq, unread_mentions_count, notification_level)
                WHERE is_following = true AND binding_state = 'active';
            CREATE INDEX idx_msg_entity_subs_binding_state ON messenger.msg_entity_subscriptions
                (company_id, chatom_channel_id, binding_state) INCLUDE (user_id, last_acl_version);
            SQL);

        foreach (['msg_entity_channels', 'msg_entity_subscriptions'] as $table) {
            $this->installPolicies('messenger.'.$table);
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE messenger.msg_search_index ADD COLUMN message_kind text;
            ALTER TABLE messenger.msg_search_index ADD CONSTRAINT msg_search_omni_kind_visibility CHECK (
                (space_key <> 'omnichannel' AND message_kind IS NULL AND message_visibility = 'internal_team')
                OR (space_key = 'omnichannel' AND message_kind IS NOT NULL AND (
                    (message_kind = 'internal_whisper' AND message_visibility = 'internal_whisper')
                    OR (message_kind IN ('external_inbound', 'external_reply', 'template_reply')
                        AND message_visibility = 'external_visible')
                ))
            ) NOT VALID;
            SQL);
        $this->installSearchPolicies();
    }

    public function uninstall(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY entity_discussions_search_read ON messenger.msg_search_index;
            DROP POLICY entity_discussions_search_insert ON messenger.msg_search_index;
            DROP POLICY omnichannel_search_insert ON messenger.msg_search_index;
            ALTER TABLE messenger.msg_search_index DROP COLUMN message_kind;
            DROP TABLE messenger.msg_entity_subscriptions;
            DROP TABLE messenger.msg_entity_channels;
            SQL);
    }

    private function installPolicies(string $table): void
    {
        $roles = 'messenger_runtime, messenger_worker';
        $maintenance = 'messenger_maintenance, messenger_migrator';
        $visible = self::visibleCompany();
        $active = self::activeCompany();
        $system = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON {$table} FROM PUBLIC, {$roles};
            GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$roles};
            GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$maintenance};
            CREATE POLICY entity_select ON {$table} FOR SELECT TO {$roles} USING ({$visible});
            CREATE POLICY entity_insert ON {$table} FOR INSERT TO {$roles} WITH CHECK ({$active});
            CREATE POLICY entity_update ON {$table} FOR UPDATE TO {$roles} USING ({$active}) WITH CHECK ({$active});
            CREATE POLICY entity_delete ON {$table} FOR DELETE TO {$roles} USING ({$active});
            CREATE POLICY entity_system_select ON {$table} FOR SELECT TO {$maintenance} USING ({$system});
            CREATE POLICY entity_system_insert ON {$table} FOR INSERT TO {$maintenance} WITH CHECK ({$system});
            CREATE POLICY entity_system_update ON {$table} FOR UPDATE TO {$maintenance} USING ({$system}) WITH CHECK ({$system});
            CREATE POLICY entity_system_delete ON {$table} FOR DELETE TO {$maintenance} USING ({$system});");
    }

    private function installSearchPolicies(): void
    {
        $roles = 'messenger_runtime, messenger_worker';
        $entity = self::activeCompany()." AND space_key = 'entity_discussions'
            AND EXISTS (SELECT 1 FROM messenger.msg_entity_channels AS channel
                WHERE channel.company_id = msg_search_index.company_id
                  AND channel.chatom_channel_id = msg_search_index.chatom_channel_id
                  AND channel.entity_type = msg_search_index.entity_type
                  AND channel.entity_id = msg_search_index.entity_id AND channel.status = 'active')";
        $omni = self::activeCompany()." AND space_key = 'omnichannel'
            AND EXISTS (SELECT 1 FROM messenger.msg_omnichannel_bindings AS binding
                WHERE binding.company_id = msg_search_index.company_id
                  AND binding.chatom_channel_id = msg_search_index.chatom_channel_id)";
        DB::unprepared("CREATE POLICY entity_discussions_search_read ON messenger.msg_search_index FOR SELECT TO {$roles} USING ({$entity});
            CREATE POLICY entity_discussions_search_insert ON messenger.msg_search_index FOR INSERT TO {$roles} WITH CHECK ({$entity});
            CREATE POLICY omnichannel_search_insert ON messenger.msg_search_index FOR INSERT TO {$roles} WITH CHECK ({$omni});");
    }

    private static function activeCompany(): string
    {
        return self::visibleCompany()." AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
    }

    private static function visibleCompany(): string
    {
        return <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
            AND company_id = ANY ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''))::uuid[])
            SQL;
    }
}
