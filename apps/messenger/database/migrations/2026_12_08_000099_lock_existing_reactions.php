<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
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
        // Chatom locks the existing row on reaction replay. PG requires UPDATE on
        // one column for FOR UPDATE. Preserve the identity of the original reaction.
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION messenger.preserve_reaction_emoji() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                RAISE EXCEPTION 'A recorded reaction emoji is immutable' USING ERRCODE = '42501';
            END $$;
            REVOKE ALL ON FUNCTION messenger.preserve_reaction_emoji() FROM PUBLIC;
            CREATE TRIGGER preserve_reaction_emoji BEFORE UPDATE OF emoji ON messenger.chatom_msg_reactions
                FOR EACH ROW WHEN (current_user = 'messenger_runtime' AND OLD.emoji IS DISTINCT FROM NEW.emoji)
                EXECUTE FUNCTION messenger.preserve_reaction_emoji();
            GRANT UPDATE (emoji) ON messenger.chatom_msg_reactions TO messenger_runtime;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            REVOKE UPDATE (emoji) ON messenger.chatom_msg_reactions FROM messenger_runtime;
            DROP TRIGGER preserve_reaction_emoji ON messenger.chatom_msg_reactions;
            DROP FUNCTION messenger.preserve_reaction_emoji();
            SQL);
    }
};
