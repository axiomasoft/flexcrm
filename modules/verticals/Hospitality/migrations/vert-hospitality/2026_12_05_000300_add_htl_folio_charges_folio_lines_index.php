<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * Additive expand migration for `vert_hospitality.htl_folio_charges` folio statement ordering.
 */
return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'vert_hospitality';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_htl_folio_charges_folio_lines
                ON vert_hospitality.htl_folio_charges (company_id, folio_id, charge_date, created_at, id);
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS vert_hospitality.idx_htl_folio_charges_folio_lines;
            SQL);
    }
};
