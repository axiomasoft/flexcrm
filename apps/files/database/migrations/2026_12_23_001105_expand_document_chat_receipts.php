<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'files'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'office_files_owner'; }
    protected function targetSchema(): string { return 'files'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE files.v_ai_chat_messages ADD COLUMN IF NOT EXISTS request_hash varchar(64);
            CREATE UNIQUE INDEX IF NOT EXISTS v_ai_chat_messages_run_role_uidx
                ON files.v_ai_chat_messages (session_id, run_id, role) WHERE run_id IS NOT NULL;
            CREATE UNIQUE INDEX IF NOT EXISTS v_ai_chat_messages_seq_uidx
                ON files.v_ai_chat_messages (session_id, seq DESC);

            CREATE INDEX IF NOT EXISTS collaboration_receipt_actor_digest_idx
                ON files.v_collaboration_receipts (tenant_id, edit_actor, sha256)
                WHERE edit_actor IS NOT NULL;

            ALTER TABLE files.recent_nodes ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.recent_nodes FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_collaboration_receipts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_collaboration_receipts FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_sessions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_sessions FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_messages ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_messages FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_rules ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_rules FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_summaries ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_summaries FORCE ROW LEVEL SECURITY;

            GRANT SELECT, INSERT, UPDATE, DELETE ON
                files.v_ai_chat_sessions, files.v_ai_chat_messages, files.v_ai_chat_rules, files.v_ai_chat_summaries
            TO office_files_runtime;
            SQL);

        $scope = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id').' IS NOT NULL'
            ." AND project_scope = 'document'"
            .' AND tenant_id = ('.RlsPolicyBuilder::gucUuidExpr('flexcrm.company_id').')::text'
            .' AND tenant_id::uuid = ANY('.RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids').')'
            .' AND tenant_id = ('.RlsPolicyBuilder::gucUuidExpr('vaulter.tenant_id').')::text'
            ." AND owner_subject = ('org_user:' || (".RlsPolicyBuilder::gucUuidExpr('flexcrm.actor_id').')::text)';
        foreach (['sessions', 'messages', 'rules', 'summaries'] as $name) {
            $table = 'v_ai_chat_'.$name;
            $parent = "EXISTS (SELECT 1 FROM files.v_ai_chat_sessions s WHERE s.session_id = {$table}.session_id)";
            $predicate = match ($name) {
                'sessions' => $scope,
                'messages' => $parent,
                default => $scope.' AND '.$parent,
            };
            $db->unprepared(<<<SQL
                DROP POLICY IF EXISTS p_{$table}_owner ON files.{$table};
                CREATE POLICY p_{$table}_owner ON files.{$table} FOR ALL TO office_files_runtime
                    USING ({$predicate}) WITH CHECK ({$predicate});
                SQL);
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Additive chat tables are retained safely across rolling rollback.
    }
};
