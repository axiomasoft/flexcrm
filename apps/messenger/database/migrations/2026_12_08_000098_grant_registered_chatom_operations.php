<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    /** Chatom baseline d8a319c3, installed by the Messenger host for three declared spaces. */
    private const array COMMON = [
        'channels', 'messages', 'attachments', 'mentions', 'reactions', 'pins', 'message_hides',
        'receipts', 'outbox', 'outbox_deliveries', 'agent_reply_slots', 'agent_reply_changes', 'space_state',
    ];
    private const array DEFAULT_ONLY = ['members', 'polls', 'poll_votes', 'audit_records', 'schema_registry'];

    public function cell(): string
    {
        return 'messenger';
    }

    protected function ownerRole(): string
    {
        return 'messenger_owner';
    }

    protected function targetSchema(): string
    {
        return 'messenger';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        foreach (['msg', 'ent', 'omni'] as $space) {
            $prefix = 'messenger.chatom_'.$space.'_';
            $tables = $space === 'msg' ? [...self::COMMON, ...self::DEFAULT_ONLY] : self::COMMON;
            $relations = implode(', ', array_map(static fn (string $table): string => $prefix.$table, $tables));
            // Earlier canonical grants gave table-wide CRUD even on installation metadata.
            $db->statement("REVOKE ALL ON TABLE {$relations} FROM messenger_runtime, messenger_worker");
            $db->unprepared(<<<SQL
                GRANT SELECT ON {$prefix}channels TO messenger_runtime;
                GRANT UPDATE (next_message_position,last_message_id,last_message_at,updated_at) ON {$prefix}channels TO messenger_runtime;
                GRANT SELECT, INSERT, DELETE ON {$prefix}messages TO messenger_runtime;
                GRANT UPDATE (sender_type,sender_id) ON {$prefix}messages TO messenger_runtime;
                GRANT SELECT, DELETE ON {$prefix}mentions, {$prefix}reactions, {$prefix}pins, {$prefix}message_hides,
                    {$prefix}receipts, {$prefix}attachments TO messenger_runtime;
                GRANT UPDATE (retention,updated_at) ON {$prefix}receipts TO messenger_runtime;
                GRANT SELECT ON {$prefix}outbox, {$prefix}outbox_deliveries TO messenger_runtime;
                GRANT UPDATE (payload,status,updated_at) ON {$prefix}outbox TO messenger_runtime;
                GRANT UPDATE (payload,progress,status,cancel_requested_at,cancel_reason,last_error_code,lease_token,leased_until,updated_at)
                    ON {$prefix}outbox_deliveries TO messenger_runtime;
                GRANT SELECT (id,message_id,tenant_fingerprint,invocation_key), UPDATE (initial_content) ON {$prefix}agent_reply_slots TO messenger_runtime;
                GRANT SELECT (slot_id), UPDATE (content) ON {$prefix}agent_reply_changes TO messenger_runtime;
                SQL);
        }
        $db->unprepared(<<<'SQL'
            GRANT INSERT ON messenger.chatom_ent_channels TO messenger_runtime;
            GRANT SELECT, INSERT, UPDATE ON messenger.chatom_msg_members TO messenger_runtime;
            GRANT INSERT, UPDATE ON messenger.chatom_msg_channels TO messenger_runtime;
            GRANT UPDATE ON messenger.chatom_msg_messages, messenger.chatom_msg_receipts TO messenger_runtime;
            GRANT INSERT ON messenger.chatom_msg_receipts, messenger.chatom_msg_reactions, messenger.chatom_msg_attachments TO messenger_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE ON messenger.chatom_msg_polls TO messenger_runtime;
            GRANT SELECT, INSERT ON messenger.chatom_msg_audit_records TO messenger_runtime;
            GRANT INSERT, UPDATE ON messenger.chatom_msg_outbox, messenger.chatom_msg_outbox_deliveries TO messenger_runtime;

            CREATE FUNCTION messenger.prune_agent_replies_v1(p_space text, p_changes boolean, p_cutoff timestamptz, p_limit integer)
                RETURNS integer LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                prefix text;
                slots text;
                changes text;
                cutoff timestamptz;
                removed integer;
            BEGIN
                prefix := CASE p_space WHEN 'default' THEN 'chatom_msg' WHEN 'entity_discussions' THEN 'chatom_ent'
                    WHEN 'omnichannel' THEN 'chatom_omni' END;
                IF prefix IS NULL OR p_changes IS NULL OR p_cutoff IS NULL OR p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 1000 THEN
                    RAISE EXCEPTION 'Invalid reply retention batch' USING ERRCODE = '22023';
                END IF;
                slots := format('messenger.%I', prefix || '_agent_reply_slots');
                changes := format('messenger.%I', prefix || '_agent_reply_changes');
                cutoff := least(p_cutoff, statement_timestamp() - interval '30 days');
                IF p_changes THEN
                    EXECUTE format('WITH expired AS (
                        SELECT c.id FROM %1$s c JOIN %2$s s ON s.id = c.slot_id
                         WHERE c.state = ''committed'' AND c.updated_at < $1 AND s.state = ''committed''
                         ORDER BY c.updated_at, c.id LIMIT $2 FOR UPDATE OF c SKIP LOCKED)
                        DELETE FROM %1$s c USING expired WHERE c.id = expired.id', changes, slots) USING cutoff, p_limit;
                ELSE
                    EXECUTE format('WITH expired AS (
                        SELECT s.id FROM %1$s s WHERE s.state = ''committed'' AND s.updated_at < $1
                           AND NOT EXISTS (SELECT FROM %2$s c WHERE c.slot_id = s.id)
                         ORDER BY s.updated_at, s.id LIMIT $2 FOR UPDATE OF s SKIP LOCKED)
                        DELETE FROM %1$s s USING expired WHERE s.id = expired.id', slots, changes) USING cutoff, p_limit;
                END IF;
                GET DIAGNOSTICS removed = ROW_COUNT;
                RETURN removed;
            END $$;
            REVOKE ALL ON FUNCTION messenger.prune_agent_replies_v1(text,boolean,timestamptz,integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION messenger.prune_agent_replies_v1(text,boolean,timestamptz,integer) TO messenger_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Restore the previous ACL snapshot to reverse the Chatom grants migration.');
    }
};
