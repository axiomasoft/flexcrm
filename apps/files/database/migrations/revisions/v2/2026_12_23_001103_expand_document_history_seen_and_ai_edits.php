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
            ALTER TABLE files.recent_nodes
                ADD COLUMN IF NOT EXISTS last_seen_revision_id uuid,
                ADD COLUMN IF NOT EXISTS last_seen_revision_number integer,
                ADD COLUMN IF NOT EXISTS last_seen_at timestamptz;
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'files.recent_nodes'::regclass AND conname = 'recent_nodes_last_seen_num_chk'
                ) THEN
                    ALTER TABLE files.recent_nodes
                        ADD CONSTRAINT recent_nodes_last_seen_num_chk
                        CHECK (last_seen_revision_number IS NULL OR last_seen_revision_number >= 1);
                END IF;
            END $$;
            ALTER TABLE files.recent_nodes ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.recent_nodes FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_collaboration_receipts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_collaboration_receipts FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_collaboration_receipts
                ADD COLUMN IF NOT EXISTS ai_assisted boolean NOT NULL DEFAULT false;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Additive metadata remains readable across rollback.
    }
};
