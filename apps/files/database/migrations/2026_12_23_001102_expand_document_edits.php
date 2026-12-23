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
            ALTER TABLE files.v_collaboration_receipts
                ADD COLUMN edit_actor uuid,
                ADD COLUMN edit_ranges jsonb,
                ADD COLUMN edit_revision_id uuid,
                ADD CHECK ((edit_actor IS NULL) = (edit_ranges IS NULL));
            CREATE INDEX collaboration_receipt_edits_idx
                ON files.v_collaboration_receipts (document_id, generation, edit_revision_id, seq)
                WHERE edit_actor IS NOT NULL;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Additive metadata remains readable across a rollback.
    }
};
