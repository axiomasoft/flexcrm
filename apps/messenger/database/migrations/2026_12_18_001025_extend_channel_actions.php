<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'messenger'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'messenger_owner'; }
    protected function targetSchema(): string { return 'messenger'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE messenger.msg_channel_history_floors (
                company_id uuid NOT NULL, channel_id uuid NOT NULL, user_id uuid NOT NULL,
                history_floor bigint NOT NULL CHECK (history_floor >= 0), history_visible boolean NOT NULL,
                PRIMARY KEY (channel_id, user_id), FOREIGN KEY (channel_id) REFERENCES messenger.channel_scopes(chatom_channel_id)
            );
            CREATE TABLE messenger.msg_channel_reaction_operations (
                account_id uuid NOT NULL, company_id uuid NOT NULL, actor_id uuid NOT NULL, operation_id uuid NOT NULL,
                space_key text NOT NULL CHECK (space_key IN ('messenger', 'entity_discussions')),
                channel_id uuid NOT NULL, message_id uuid NOT NULL, emoji text NOT NULL CHECK (octet_length(emoji) BETWEEN 1 AND 64),
                desired boolean NOT NULL, created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (account_id, actor_id, operation_id)
            );
            GRANT UPDATE (body, content, revision, edited_at, deleted_at, updated_at, reaction_summary) ON messenger.chatom_ent_messages TO messenger_runtime;
            GRANT INSERT ON messenger.chatom_ent_reactions TO messenger_runtime;
            SQL);
        $company = "company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $member = "EXISTS (SELECT 1 FROM messenger.chatom_msg_members AS member
            JOIN messenger.channel_scopes AS channel ON channel.chatom_channel_id = member.channel_id
            WHERE member.channel_id = msg_channel_history_floors.channel_id AND channel.company_id = msg_channel_history_floors.company_id
            AND member.actor_type = 'user' AND member.actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), ''))
            AND member.left_at IS NULL";
        $read = "{$company} AND {$member})";
        $write = "{$company} AND {$member} AND (
            (channel.channel_kind IN ('team_private', 'team_public', 'group_dm') AND member.channel_role IN ('owner', 'moderator'))
            OR (channel.channel_kind = 'announcement' AND member.channel_role = 'owner')))";
        $rls->forTable('msg_channel_history_floors', 'msg_history_floor')
            ->forRuntimeRoles(['messenger_runtime'])
            ->withMaintenanceRole('messenger_maintenance')
            ->withDenyGuardGuc('flexcrm.company_id')
            ->allowDelete(false)
            ->withCustomPredicates(select: $read, insert: $write, updateUsing: $write, updateCheck: $write, delete: $write)
            ->applyToTable();
        $scope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)"
            ." AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)"
            ." AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $rls->forTable('msg_channel_reaction_operations', 'msg_reaction_operation')
            ->forRuntimeRoles(['messenger_runtime'])
            ->withMaintenanceRole('messenger_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->appendOnlyWorm()
            ->withCustomPredicates(select: $scope, insert: $scope, updateUsing: $scope, updateCheck: $scope, delete: $scope)
            ->applyToTable();
        $db->unprepared(<<<'SQL'
            REVOKE ALL ON messenger.msg_channel_history_floors FROM PUBLIC, messenger_worker;
            GRANT SELECT, INSERT ON messenger.msg_channel_history_floors TO messenger_runtime;
            REVOKE UPDATE ON messenger.msg_channel_history_floors FROM messenger_runtime;
            GRANT UPDATE (history_floor, history_visible) ON messenger.msg_channel_history_floors TO messenger_runtime;
            GRANT SELECT ON messenger.msg_channel_history_floors TO flexcrm_archiver, flexcrm_replicator;
            REVOKE ALL ON messenger.msg_channel_reaction_operations FROM PUBLIC, messenger_worker;
            GRANT SELECT, INSERT ON messenger.msg_channel_reaction_operations TO messenger_runtime;
            GRANT SELECT ON messenger.msg_channel_reaction_operations TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Disable channel mutations and retain operation receipts and history floors.');
    }
};
